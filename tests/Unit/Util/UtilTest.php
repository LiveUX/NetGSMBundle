<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Tests\Unit\Util;

use DateTimeImmutable;
use DateTimeZone;
use LiveUX\NetgsmBundle\Config\AccountConfig;
use LiveUX\NetgsmBundle\Enum\SmsEncoding;
use LiveUX\NetgsmBundle\Exception\ConfigurationException;
use LiveUX\NetgsmBundle\Exception\InvalidPhoneNumberException;
use LiveUX\NetgsmBundle\Http\MultipartBodyBuilder;
use LiveUX\NetgsmBundle\Sms\Request\TemplateMessageItem;
use LiveUX\NetgsmBundle\Sms\Response\BalanceEntry;
use LiveUX\NetgsmBundle\Sms\Response\BalanceListResponse;
use LiveUX\NetgsmBundle\Util\DateTimeFormatter;
use LiveUX\NetgsmBundle\Util\DecimalParser;
use LiveUX\NetgsmBundle\Util\PayloadCaster;
use LiveUX\NetgsmBundle\Util\PhoneNumberNormalizer;
use LiveUX\NetgsmBundle\Util\SecretRedactor;
use LiveUX\NetgsmBundle\Util\XmlEscaper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Stringable;

final class UtilTest extends TestCase
{
    #[DataProvider('provideSmsPhoneNumbers')]
    public function testSmsRecipientNormalization(string $input, string $expected): void
    {
        self::assertSame($expected, PhoneNumberNormalizer::toSmsRecipient($input));
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function provideSmsPhoneNumbers(): iterable
    {
        yield 'local with leading zero and spaces' => ['0532 123 45 67', '+905321234567'];
        yield 'local 10 digits mobile' => ['5321234567', '+905321234567'];
        yield 'local 10 digits landline' => ['2121234567', '+902121234567'];
        yield 'domestic 12 digits' => ['905321234567', '+905321234567'];
        yield 'e164 turkish' => ['+905321234567', '+905321234567'];
        yield 'double zero turkish' => ['0090 532 123 45 67', '+905321234567'];
        yield 'international e164' => ['+49 151 2345678', '+491512345678'];
        yield 'international netgsm dash' => ['-491512345678', '-491512345678'];
    }

    public function testSmsRecipientRejectsInvalidAndNonTurkish10DigitNumbers(): void
    {
        $caughtShort = false;
        try {
            PhoneNumberNormalizer::toSmsRecipient('12345');
        } catch (InvalidPhoneNumberException) {
            $caughtShort = true;
        }
        self::assertTrue($caughtShort);

        // Bare 10-digit non-Turkish prefix (e.g. US 1415555123 without +) must NOT become +901415555123
        self::assertSame('+1415555123', PhoneNumberNormalizer::toSmsRecipient('1415555123'));
        // Trailing newline must NOT pass regex validation ($ vs \z)
        self::assertFalse(PhoneNumberNormalizer::isValidSmsRecipient("+905321234567\n"));
        self::assertFalse(PhoneNumberNormalizer::isValidOtpRecipient("+905321234567\n"));

        // Arbitrary text/emails/extensions/leading-dash-in-OTP must NEVER turn into valid phone numbers
        foreach (['Error 404 on 2026-01-01', 'user@example.com 123456789', '5321234567 ext 12', '-abc123456789'] as $badPhone) {
            $caught = false;
            try {
                PhoneNumberNormalizer::toSmsRecipient($badPhone);
            } catch (InvalidPhoneNumberException) {
                $caught = true;
            }
            self::assertTrue($caught, 'Expected InvalidPhoneNumberException for: ' . $badPhone);
        }

        $caughtDashOtp = false;
        try {
            PhoneNumberNormalizer::toOtpRecipient('-905321234567');
        } catch (InvalidPhoneNumberException) {
            $caughtDashOtp = true;
        }
        self::assertTrue($caughtDashOtp);

        // Blacklist accepts domestic Turkish mobile & landline (+90XXXXXXXXXX), rejecting international numbers
        self::assertSame('+905321234567', PhoneNumberNormalizer::toBlacklistNumber('0532 123 45 67'));
        self::assertSame('+902121234567', PhoneNumberNormalizer::toBlacklistNumber('0212 123 45 67'));
        foreach (['+491512345678', '-491512345678', '00491512345678', ''] as $badBlacklist) {
            $caughtBadBlacklist = false;
            try {
                PhoneNumberNormalizer::toBlacklistNumber($badBlacklist);
            } catch (InvalidPhoneNumberException) {
                $caughtBadBlacklist = true;
            }
            self::assertTrue($caughtBadBlacklist, 'Expected InvalidPhoneNumberException for blacklist: ' . $badBlacklist);
        }
    }

    public function testOtpRecipientNormalization(): void
    {
        self::assertSame('+905321234567', PhoneNumberNormalizer::toOtpRecipient('0532 123 45 67'));
        self::assertSame('+905000000000', PhoneNumberNormalizer::toOtpRecipient('+905000000000'));
    }

    public function testOtpRecipientRejectsLandlineAndInternational(): void
    {
        $caughtLandline = false;
        try {
            PhoneNumberNormalizer::toOtpRecipient('+902121234567');
        } catch (InvalidPhoneNumberException) {
            $caughtLandline = true;
        }
        self::assertTrue($caughtLandline);

        $this->expectException(InvalidPhoneNumberException::class);
        PhoneNumberNormalizer::toOtpRecipient('+491512345678');
    }

    public function testDateTimeFormatterHandlesIsoTurkeyTimeAndWebhookFormats(): void
    {
        $utc = new DateTimeImmutable('2026-09-10 09:00:00', new DateTimeZone('UTC'));
        self::assertSame('2026-09-10 12:00:00', DateTimeFormatter::formatTurkey($utc, 'Y-m-d H:i:s'));
        self::assertSame('100920261200', DateTimeFormatter::formatTurkey($utc, 'dmYHi'));

        $dt = new DateTimeImmutable('2026-09-10 09:00:00', new DateTimeZone('+03:00'));
        self::assertSame('2026-09-10T09:00:00+03:00', DateTimeFormatter::formatIso8601($dt));

        $parsed = DateTimeFormatter::parseNullableIso8601('2026-09-10T09:00:00+03:00');
        self::assertNotNull($parsed);
        self::assertSame('2026-09-10T09:00:00+03:00', $parsed->format(DateTimeImmutable::ATOM));

        $webhookDt = DateTimeFormatter::parseWebhookDateTime('2026-10-01 14:25:30');
        self::assertNotNull($webhookDt);
        self::assertSame('+03:00', $webhookDt->format('P'));
        self::assertSame('2026-10-01 14:25:30', $webhookDt->format('Y-m-d H:i:s'));

        self::assertNull(DateTimeFormatter::parseWebhookDateTime(''));
        self::assertNull(DateTimeFormatter::parseWebhookDateTime('0000-00-00 00:00:00'));
        self::assertNull(DateTimeFormatter::parseWebhookDateTime('2026-02-31 12:00:00'));
        self::assertNull(DateTimeFormatter::parseWebhookDateTime('-1'));
        self::assertNull(DateTimeFormatter::parseNullableIso8601('invalid-date-string'));
        self::assertNull(DateTimeFormatter::parseNullableIso8601('0000-00-00T00:00:00Z'));
        self::assertNull(DateTimeFormatter::parseNullableIso8601('-1'));
        self::assertNull(DateTimeFormatter::parseNullableIso8601('123456'));
    }

    public function testBalanceResponsesHandleTurkishUppercaseDottedI(): void
    {
        $list = BalanceListResponse::fromArray([
            'balance' => [
                ['amount' => 500, 'balance_name' => 'ADET SMS PAKETİ'],
                ['amount' => '125,500', 'balance_name' => 'KREDİ BAKİYE'],
            ],
        ]);

        self::assertTrue($list->entries[1]->isCreditBalance());
        self::assertSame(125.5, $list->getCreditAmount());
        self::assertSame('125,500', $list->findByName('kredi bakiye')?->amountRaw);
        self::assertSame('500', $list->findByName('adet sms paketi')?->amountRaw);
        self::assertSame('kredi bakiye', BalanceEntry::normalizeName('  KREDİ BAKİYE  '));
    }

    public function testTemplateMessageItemStringifiesAllParamValues(): void
    {
        $item = new TemplateMessageItem(42, '05321234567', [
            'otp' => 123456,
            'amount' => 99.5,
            'verified' => true,
            'name' => 'Ali',
        ]);

        self::assertSame([
            'templateId' => 42,
            'recipient' => '+905321234567',
            'params' => [
                'otp' => '123456',
                'amount' => '99.5',
                'verified' => 'true',
                'name' => 'Ali',
            ],
        ], $item->toArray());
    }

    public function testDecimalParserHandlesTurkishCreditsAndNumbers(): void
    {
        self::assertSame(92.15, DecimalParser::parseNullableFloat('92,150'));
        self::assertSame(1250.5, DecimalParser::parseNullableFloat('1.250,50'));
        self::assertSame(1250.5, DecimalParser::parseNullableFloat('1,250.50'));
        self::assertSame(277.0, DecimalParser::parseNullableFloat(277));
        self::assertSame(242.5, DecimalParser::parseNullableFloat(242.5));
        self::assertSame(767.0, DecimalParser::parseNullableFloat('767'));
        self::assertNull(DecimalParser::parseNullableFloat(\INF));
        self::assertNull(DecimalParser::parseNullableFloat(''));
        self::assertNull(DecimalParser::parseNullableFloat(null));
        foreach (['1,,2.5', '1..2,5', '1,2,3.4', ',5', '5,', '.5', '5.', '1,5e2'] as $malformedDecimal) {
            self::assertNull(DecimalParser::parseNullableFloat($malformedDecimal), 'Expected null for: ' . $malformedDecimal);
        }

        // PayloadCaster guards against (bool) 'false' === true, array-to-string warnings, and PHP_INT_MAX overflow
        self::assertFalse(PayloadCaster::toBool('false', true));
        self::assertTrue(PayloadCaster::toBool('true', false));
        self::assertSame('', PayloadCaster::toString(['unexpected']));
        self::assertSame(42, PayloadCaster::toNullableInt('0042'));
        self::assertSame(0, PayloadCaster::toNullableInt('-0'));
        self::assertNull(PayloadCaster::toNullableInt('42.5'));
        self::assertNull(PayloadCaster::toNullableInt('99999999999999999999999'));

        // SecretRedactor scrubs HTML-encoded queries, XML tags, JSON values, URL userinfo, and overlapping secrets longest-first
        $acc = new AccountConfig(name: 'sec', password: 'test', apiKey: 'test-1111-2222-3333');
        $dirty = '?usercode=850&amp;password=test <password>test</password> {"accessToken":"tok123"} https://u:p@proxy.local key=test-1111-2222-3333';
        $clean = SecretRedactor::scrubText($dirty, $acc);
        self::assertStringNotContainsString('test-1111-2222-3333', $clean);
        self::assertStringNotContainsString('1111-2222-3333', $clean);
        self::assertStringNotContainsString('tok123', $clean);
        self::assertStringNotContainsString('u:p@', $clean);

        $ampAcc = new AccountConfig(name: 'amp', password: 'pass&');
        self::assertSame('Body echoed [REDACTED] here', SecretRedactor::scrubText('Body echoed pass&amp; here', $ampAcc));
        self::assertSame('Body%20echoed%20[REDACTED]%20here', SecretRedactor::scrubText(rawurlencode('Body echoed pass& here'), $ampAcc));

        // Known secrets with '&' or "'" in query/HTML/JSON/URL-encoded contexts never leak suffixes or HTML &#039; entities
        $ampTailAcc = new AccountConfig(name: 'tail', password: 'pass&secretTail');
        self::assertSame('?password=[REDACTED]&amp;other=1', SecretRedactor::scrubText('?password=pass&amp;secretTail&amp;other=1', $ampTailAcc));
        $quoteAcc = new AccountConfig(name: 'quote', password: "my'secret'pw");
        self::assertSame('Error: [REDACTED]', SecretRedactor::scrubText('Error: ' . htmlspecialchars("my'secret'pw", \ENT_QUOTES, 'UTF-8'), $quoteAcc));

        // Short secrets (4-7 chars) redact after %XX / \n delimiters without mangling phone numbers or Turkish UTF-8 words
        self::assertSame('url=http%3A%2F%2Fhost%3Fpassword%3D[REDACTED]%26x%3D1', SecretRedactor::scrubText('url=http%3A%2F%2Fhost%3Fpassword%3Dtest%26x%3D1', $acc));
        self::assertSame('{"detail":"err:\n[REDACTED]\n"}', SecretRedactor::scrubText('{"detail":"err:\ntest\n"}', $acc));
        $utfAcc = new AccountConfig(name: 'utf', password: 'kaya');
        self::assertSame('taçkaya [REDACTED]', SecretRedactor::scrubText('taçkaya kaya', $utfAcc));
        $twoCharUtfAcc = new AccountConfig(name: 'two', password: 'üç');
        self::assertSame('üç mesaj', SecretRedactor::scrubText('üç mesaj', $twoCharUtfAcc));

        // redactObject normalizes BackedEnum, DateTimeInterface, Stringable, and Closure safely for Web Profiler serialization
        $stringableSecret = new class implements Stringable {
            public function __toString(): string
            {
                return 'Bearer test-1111-2222-3333';
            }
        };
        $sanitizedObj = SecretRedactor::redactObject([
            'encoding' => SmsEncoding::TURKISH,
            'at' => new DateTimeImmutable('2026-10-01T12:00:00+03:00'),
            'str' => $stringableSecret,
            'fn' => static fn (): int => 1,
        ], $acc);
        self::assertSame('TURKISH', $sanitizedObj['encoding']);
        self::assertSame('2026-10-01T12:00:00+03:00', $sanitizedObj['at']);
        self::assertStringNotContainsString('test-1111-2222-3333', (string) $sanitizedObj['str']);
        self::assertSame('[object Closure]', $sanitizedObj['fn']);

        // XmlEscaper strips illegal XML 1.0 control chars and rejects invalid UTF-8
        self::assertSame('ab&amp;c', XmlEscaper::escape("a\x00\x07b&c"));
        $caughtBadUtf8 = false;
        try {
            XmlEscaper::escape("\xFF\xFE");
        } catch (ConfigurationException) {
            $caughtBadUtf8 = true;
        }
        self::assertTrue($caughtBadUtf8);

        // MultipartBodyBuilder handles numeric field keys, strips path traversal, and falls back when filename sanitizes empty
        $mp = MultipartBodyBuilder::build(
            ['0' => 'zero'],
            [
                '0' => ['content' => 'abc', 'filename' => '../../etc/passwd'],
                'f2' => ['content' => 'xyz', 'filename' => "\"\r\n\\"],
            ],
        );
        self::assertStringContainsString('name="0"; filename="passwd"', $mp['body']);
        self::assertStringContainsString('name="f2"; filename="upload.bin"', $mp['body']);
        self::assertStringNotContainsString('../../', $mp['body']);
    }
}
