<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Tests\Unit\FaxAndLandline;

use DateTimeImmutable;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Exception\ApiException;
use LiveUX\NetgsmBundle\Exception\AuthenticationException;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\RateLimitException;
use LiveUX\NetgsmBundle\Exception\TransportException;
use LiveUX\NetgsmBundle\Fax\Enum\FaxStatus;
use LiveUX\NetgsmBundle\Fax\FaxClient;
use LiveUX\NetgsmBundle\Fax\Request\FaxReportQuery;
use LiveUX\NetgsmBundle\Fax\Request\SendFaxRequest;
use LiveUX\NetgsmBundle\Http\LegacyHttpClient;
use LiveUX\NetgsmBundle\Landline\Enum\CallDirection;
use LiveUX\NetgsmBundle\Landline\LandlineClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class FaxAndLandlineClientTest extends TestCase
{
    public function testFaxTwoStepUploadSendIncomingAndReports(): void
    {
        $sendCalls = 0;
        $mockHttp = new MockHttpClient(static function (string $method, string $url) use (&$sendCalls): MockResponse {
            $path = (string) parse_url($url, \PHP_URL_PATH);

            if ($path === '/fax/send') {
                ++$sendCalls;

                return $sendCalls === 1 ? new MockResponse('0') : new MockResponse('53545');
            }

            if ($path === '/fax/receive') {
                return new MockResponse("3121112233 | 21.09.2026 | | SUCCESS | https://cdn/in.pdf\n");
            }

            if ($path === '/fax/report') {
                return new MockResponse("53545\t3121112233\t1\t42\n");
            }

            return new MockResponse('');
        });

        $account = new AccountConfig(name: 'office', username: '8500000000', password: 'secret');
        $fax = new FaxClient($account, new LegacyHttpClient($mockHttp));

        $tmpPdf = sys_get_temp_dir() . '/liveux_test_fax.pdf';
        file_put_contents($tmpPdf, '%PDF-1.4 TEST');
        try {
            $sent = $fax->uploadAndSend($tmpPdf, ['3121112233']);
            self::assertSame('53545', $sent->jobId);
            self::assertSame(2, $sendCalls);
        } finally {
            @unlink($tmpPdf);
        }

        $incoming = $fax->getIncomingFaxes(new DateTimeImmutable('2026-09-20 00:00:00'), new DateTimeImmutable('2026-09-22 00:00:00'));
        self::assertCount(1, $incoming);
        self::assertSame('SUCCESS', $incoming[0]->status);
        self::assertSame('https://cdn/in.pdf', $incoming[0]->fileUrl);

        $reports = $fax->getReports(new FaxReportQuery([2 => '53545']));
        self::assertCount(1, $reports);
        self::assertSame(FaxStatus::SENT, $reports[0]->status);
        self::assertSame('42', $reports[0]->duration);

        // Netgsm type=0 3-col & duration-less fax reports, >PHP_INT_MAX jobId, FAILED/anonymous & trailing-pipe incoming faxes
        $faxEdgeClient = new FaxClient($account, new LegacyHttpClient(new MockHttpClient([
            new MockResponse("3121112233\t1\t42\n3121112234\t4\n"),
            new MockResponse("888999\t3121112233\t4\n"),
            new MockResponse('12345678901234567890123456'),
            new MockResponse("3121112233 | 21.09.2026 10:00 | FAILED | \n | 21.09.2026 10:05 | SUCCESS | https://cdn/anon.pdf\n3121112233 | 21.09.2026 10:10 | SUCCESS | https://cdn/trail.pdf |\n"),
            new MockResponse('|||'),
            new MockResponse("987654\t60<br>987655\t60<br>"),
        ])));
        $type0FaxReports = $faxEdgeClient->getReports(new FaxReportQuery(['888999']));
        self::assertCount(2, $type0FaxReports);
        self::assertSame('888999', $type0FaxReports[0]->jobId);
        self::assertSame('3121112233', $type0FaxReports[0]->phone);
        self::assertSame(FaxStatus::SENT, $type0FaxReports[0]->status);
        self::assertSame('42', $type0FaxReports[0]->duration);
        self::assertSame('888999', $type0FaxReports[1]->jobId);
        self::assertSame('3121112234', $type0FaxReports[1]->phone);
        self::assertSame(4, $type0FaxReports[1]->rawStatus);
        self::assertSame('', $type0FaxReports[1]->duration);

        $fullNoDurationReports = $faxEdgeClient->getReports(new FaxReportQuery(['888999', '888998']));
        self::assertCount(1, $fullNoDurationReports);
        self::assertSame('888999', $fullNoDurationReports[0]->jobId);
        self::assertSame('', $fullNoDurationReports[0]->duration);

        self::assertSame('12345678901234567890123456', $faxEdgeClient->send(new SendFaxRequest('ref-huge', ['3121112233']))->jobId);

        $edgeIncoming = $faxEdgeClient->getIncomingFaxes(new DateTimeImmutable('2026-09-20 00:00:00'), new DateTimeImmutable('2026-09-22 00:00:00'));
        self::assertCount(3, $edgeIncoming);
        self::assertSame('FAILED', $edgeIncoming[0]->status);
        self::assertSame('', $edgeIncoming[0]->fileUrl);
        self::assertSame('', $edgeIncoming[1]->senderPhone);
        self::assertSame('https://cdn/anon.pdf', $edgeIncoming[1]->fileUrl);
        self::assertSame('SUCCESS', $edgeIncoming[2]->status);
        self::assertSame('https://cdn/trail.pdf', $edgeIncoming[2]->fileUrl);

        $caughtPipeGarbage = false;
        try {
            $faxEdgeClient->getIncomingFaxes(new DateTimeImmutable('2026-09-20 00:00:00'), new DateTimeImmutable('2026-09-22 00:00:00'));
        } catch (ApiException) {
            $caughtPipeGarbage = true;
        }
        self::assertTrue($caughtPipeGarbage);

        // Per-job "<bulkId> 60" not-found rows return empty list instead of throwing ApiException
        self::assertSame([], $faxEdgeClient->getReports(new FaxReportQuery(['987654', '987655'])));

        // /fax/report & /fax/receive error code 80 map to RateLimitException; /fax/send rejects code 101 as bogus jobId
        $faxReportErr = new FaxClient($account, new LegacyHttpClient(new MockHttpClient([
            new MockResponse('80'),
            new MockResponse('UNEXPECTED_FAX_TEXT'),
            new MockResponse('80'),
            new MockResponse('101'),
        ])));
        $caughtFaxRateLimit = false;
        try {
            $faxReportErr->getReports(new FaxReportQuery(['53545']));
        } catch (RateLimitException) {
            $caughtFaxRateLimit = true;
        }
        self::assertTrue($caughtFaxRateLimit);

        $caughtFaxGarbage = false;
        try {
            $faxReportErr->getReports(new FaxReportQuery(['53545']));
        } catch (ApiException) {
            $caughtFaxGarbage = true;
        }
        self::assertTrue($caughtFaxGarbage);

        $caughtIncomingRateLimit = false;
        try {
            $faxReportErr->getIncomingFaxes(new DateTimeImmutable('-1 day'), new DateTimeImmutable('now'));
        } catch (RateLimitException) {
            $caughtIncomingRateLimit = true;
        }
        self::assertTrue($caughtIncomingRateLimit);

        $caughtSend101 = false;
        try {
            $faxReportErr->send(new SendFaxRequest('ref-101', ['3121112233']));
        } catch (ApiException) {
            $caughtSend101 = true;
        }
        self::assertTrue($caughtSend101);

        // uploadAndSend must validate SendFaxRequest BEFORE uploading any file (0 HTTP calls on invalid args)
        $orphanUploadCalls = 0;
        $guardHttp = new MockHttpClient(static function () use (&$orphanUploadCalls): MockResponse {
            ++$orphanUploadCalls;

            return new MockResponse('0');
        });
        $guardFax = new FaxClient($account, new LegacyHttpClient($guardHttp));
        $caughtPreValidation = false;
        try {
            $guardFax->uploadAndSend('/nonexistent/file.pdf', []);
        } catch (ConfigurationException) {
            $caughtPreValidation = true;
        }
        self::assertTrue($caughtPreValidation);
        self::assertSame(0, $orphanUploadCalls);

        // HTTP 200 error bodies echoing password in Fax & Landline clients must be scrubbed & truncated
        $secretAcc = new AccountConfig(name: 'office', username: '8500000000', password: 'FaxLandlineSecret99');
        $faxLeakClient = new FaxClient($secretAcc, new LegacyHttpClient(new MockHttpClient(new MockResponse('Proxy error ?usercode=8500000000&password=FaxLandlineSecret99 ' . str_repeat('A', 400)))));
        try {
            $faxLeakClient->getIncomingFaxes(new DateTimeImmutable('-1 day'), new DateTimeImmutable('now'));
            self::fail('Expected ApiException on Fax HTTP 200 leak');
        } catch (ApiException $e) {
            self::assertStringNotContainsString('FaxLandlineSecret99', $e->getMessage());
            self::assertLessThan(350, strlen($e->getMessage()));
        }

        $landlineLeakClient = new LandlineClient($secretAcc, new LegacyHttpClient(new MockHttpClient(new MockResponse(json_encode(['code' => '99', 'message' => 'Auth failed for password=FaxLandlineSecret99'], JSON_THROW_ON_ERROR)))));
        try {
            $landlineLeakClient->getCallDetails();
            self::fail('Expected ApiException on Landline HTTP 200 leak');
        } catch (ApiException $e) {
            self::assertStringNotContainsString('FaxLandlineSecret99', $e->getMessage());
        }

        // Partial scheduling window (startAt without stopAt) must be rejected
        $this->expectException(ConfigurationException::class);
        new SendFaxRequest('ref-1', ['3121112233'], new DateTimeImmutable('+1 hour'));
    }

    public function testLandlineCallDetailsAndVoicemailSupportXmlAndJson(): void
    {
        $mockHttp = new MockHttpClient([
            // 1. XML call details (empty <totalRecord/> falls back to entry count 1, not 0)
            new MockResponse('<?xml version="1.0"?><xml><main><entry><caller>8500000000</caller><called>5321234567</called><date>08.04.2026 11:08:48</date><duration>00:00:10</duration><call_status>4</call_status></entry><meta><totalRecord/><currentPage>1</currentPage><perPage>100</perPage></meta></main></xml>'),
            // 2. XML voicemail
            new MockResponse('<?xml version="1.0"?><xml><main><entry><audioid>31305928</audioid><sender>"5321234567"</sender><date>12.03.2026 15:55</date><duration>15</duration><file>https://sesdosya.netgsm.com.tr/upload.php?id=1</file></entry></main></xml>'),
            // 3. JSON call details with entry + meta
            new MockResponse(json_encode([
                'entry' => [
                    ['caller' => '8500000000', 'called' => '5339998877', 'date' => '09.04.2026 12:00:00', 'duration' => '00:00:25', 'call_status' => '4'],
                ],
                'meta' => ['totalRecord' => 1, 'currentPage' => 1, 'perPage' => 100],
            ], JSON_THROW_ON_ERROR)),
            // 4. JSON meta-only (0 rows) — must NOT create a bogus empty CallDetailEntry from meta!
            new MockResponse(json_encode(['meta' => ['totalRecord' => 0, 'currentPage' => 1, 'perPage' => 100]], JSON_THROW_ON_ERROR)),
            // 5. JSON voicemail
            new MockResponse(json_encode(['data' => [['audioid' => '9988', 'sender' => '"5321112233"', 'date' => '12.03.2026 16:00', 'duration' => 9, 'file' => 'https://cdn/vm.wav']]], JSON_THROW_ON_ERROR)),
            // 6. JSON auth error code 30
            new MockResponse(json_encode(['code' => '30'], JSON_THROW_ON_ERROR)),
            // 7. JSON unrecognized error code 99 must throw ApiException instead of returning empty list
            new MockResponse(json_encode(['code' => '99', 'message' => 'Custom landline error'], JSON_THROW_ON_ERROR)),
            // 8. XML error node <main><code>30</code></main> must throw AuthenticationException
            new MockResponse('<?xml version="1.0"?><xml><main><code>30</code></main></xml>'),
            // 9. Unrelated XHTML page must throw ApiException instead of returning empty list
            new MockResponse('<html><body>503 Maintenance</body></html>'),
            // 10. JSON status:false, status:"error", error:true, error:{message:...} envelopes must throw ApiException
            new MockResponse(json_encode(['status' => false, 'message' => 'Denied'], JSON_THROW_ON_ERROR)),
            new MockResponse(json_encode(['status' => 'error', 'message' => 'StatusErr'], JSON_THROW_ON_ERROR)),
            new MockResponse(json_encode(['error' => true, 'message' => 'BoolErr'], JSON_THROW_ON_ERROR)),
            new MockResponse(json_encode(['error' => ['message' => 'ObjErr']], JSON_THROW_ON_ERROR)),
            // 11. Single JSON entry with caller=null (withheld caller ID) must NOT be silently dropped
            new MockResponse(json_encode(['entry' => ['caller' => null, 'called' => '8500000000', 'date' => '08.04.2026 11:08:48', 'duration' => '00:00:10', 'call_status' => '1'], 'meta' => ['totalRecord' => 1, 'currentPage' => 1, 'perPage' => 100]], JSON_THROW_ON_ERROR)),
            // 12. Legacy code 80 maps to RateLimitException
            new MockResponse('80'),
            // 13. Scalar <xml><main>30</main></xml> must throw AuthenticationException (never return empty 200)
            new MockResponse('<?xml version="1.0"?><xml><main>30</main></xml>'),
            // 14. <xml><code>40</code></xml> and <xml/> return empty results cleanly
            new MockResponse('<?xml version="1.0"?><xml><code>40</code></xml>'),
            new MockResponse('<?xml version="1.0"?><xml/>'),
            // 15. <cdr> item tag variant parses cleanly
            new MockResponse('<?xml version="1.0"?><xml><main><cdr><caller>850</caller><called>532</called><date>08.04.2026 11:08:48</date><duration>00:00:05</duration><call_status>4</call_status></cdr></main></xml>'),
            // 16. <!DOCTYPE html> throws ApiException; internal XML <!ENTITY> throws TransportException
            new MockResponse('<!DOCTYPE html><html><body>502 Bad Gateway</body></html>'),
            new MockResponse('<?xml version="1.0"?><!DOCTYPE lolz [<!ENTITY lol "lol">]><xml/>'),
            // 17. Malformed XML must throw TransportException
            new MockResponse('<not-closed-xml'),
        ]);

        $account = new AccountConfig(name: 'office', username: '8500000000', password: 'secret');
        $landline = new LandlineClient($account, new LegacyHttpClient($mockHttp));

        $callsXml = $landline->getCallDetails(new DateTimeImmutable('2026-04-08 10:00:00'), CallDirection::OUTGOING);
        self::assertSame(1, $callsXml->totalRecord);
        self::assertSame('5321234567', $callsXml->entries[0]->called);

        $vmXml = $landline->getVoicemailMessages(new DateTimeImmutable('2026-03-12 00:00:00'), new DateTimeImmutable('2026-03-13 00:00:00'));
        self::assertCount(1, $vmXml);
        self::assertSame('31305928', $vmXml[0]->audioId);

        $callsJson = $landline->getCallDetails(new DateTimeImmutable('2026-04-09 10:00:00'), CallDirection::OUTGOING);
        self::assertCount(1, $callsJson->entries);
        self::assertSame('5339998877', $callsJson->entries[0]->called);

        $emptyMetaJson = $landline->getCallDetails(new DateTimeImmutable('2026-04-09 10:00:00'));
        self::assertCount(0, $emptyMetaJson->entries);
        self::assertSame(0, $emptyMetaJson->totalRecord);

        $vmJson = $landline->getVoicemailMessages(new DateTimeImmutable('2026-03-12 00:00:00'), new DateTimeImmutable('2026-03-13 00:00:00'));
        self::assertCount(1, $vmJson);
        self::assertSame('9988', $vmJson[0]->audioId);
        self::assertSame('5321112233', $vmJson[0]->sender);

        $caughtAuth = false;
        try {
            $landline->getCallDetails();
        } catch (AuthenticationException) {
            $caughtAuth = true;
        }
        self::assertTrue($caughtAuth);

        $caughtUnknownError = false;
        try {
            $landline->getCallDetails();
        } catch (ApiException $e) {
            $caughtUnknownError = $e->rawErrorCode === '99' && str_contains($e->getMessage(), 'Custom landline error');
        }
        self::assertTrue($caughtUnknownError);

        $caughtXmlAuth = false;
        try {
            $landline->getCallDetails();
        } catch (AuthenticationException) {
            $caughtXmlAuth = true;
        }
        self::assertTrue($caughtXmlAuth);

        $caughtXhtml = false;
        try {
            $landline->getCallDetails();
        } catch (ApiException) {
            $caughtXhtml = true;
        }
        self::assertTrue($caughtXhtml);

        foreach (['Denied', 'StatusErr', 'BoolErr', 'ObjErr'] as $expectedDetail) {
            $caughtEnvelope = false;
            try {
                $landline->getCallDetails();
            } catch (ApiException $e) {
                $caughtEnvelope = str_contains($e->getMessage(), $expectedDetail);
            }
            self::assertTrue($caughtEnvelope, 'Expected ApiException containing: ' . $expectedDetail);
        }

        $withheldCaller = $landline->getCallDetails();
        self::assertCount(1, $withheldCaller->entries);
        self::assertSame('', $withheldCaller->entries[0]->caller);
        self::assertSame('8500000000', $withheldCaller->entries[0]->called);

        $caughtCode80 = false;
        try {
            $landline->getCallDetails();
        } catch (RateLimitException) {
            $caughtCode80 = true;
        }
        self::assertTrue($caughtCode80);

        $caughtScalarXmlAuth = false;
        try {
            $landline->getCallDetails();
        } catch (AuthenticationException) {
            $caughtScalarXmlAuth = true;
        }
        self::assertTrue($caughtScalarXmlAuth);

        self::assertSame([], $landline->getCallDetails(direction: CallDirection::INCOMING)->entries);
        self::assertSame([], $landline->getCallDetails(direction: CallDirection::MISSED)->entries);
        self::assertCount(1, $landline->getCallDetails(direction: CallDirection::OUTGOING)->entries);

        $caughtDoctypeHtml = false;
        try {
            $landline->getCallDetails();
        } catch (ApiException) {
            $caughtDoctypeHtml = true;
        }
        self::assertTrue($caughtDoctypeHtml);

        $caughtXmlEntity = false;
        try {
            $landline->getCallDetails();
        } catch (TransportException) {
            $caughtXmlEntity = true;
        }
        self::assertTrue($caughtXmlEntity);

        $this->expectException(TransportException::class);
        $landline->getCallDetails();
    }

    public function testLegacyHttpClientBlocksSandboxModeWithoutOverride(): void
    {
        $sandbox = new AccountConfig(name: 'sb', sandbox: true, username: '850', password: 'pw');
        $fax = new FaxClient($sandbox, new LegacyHttpClient(new MockHttpClient()));

        $this->expectException(ConfigurationException::class);
        $fax->getIncomingFaxes(new DateTimeImmutable('-1 day'), new DateTimeImmutable('now'));
    }
}
