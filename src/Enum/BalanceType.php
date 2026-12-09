<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Enum;

/**
 * Query modes (`stip`) for `GET /balance`.
 *
 * - {@see self::ASSETS}: Remaining packages and campaigns grouped by asset name (`BalanceListResponse`).
 * - {@see self::SUMMARY}: Single-line account summary (`BalanceSummaryResponse`).
 * - {@see self::ASSETS_AND_CREDIT}: Remaining packages/campaigns plus trailing TRY credit balance (`BalanceListResponse`).
 */
enum BalanceType: int
{
    case ASSETS = 1;
    case SUMMARY = 2;
    case ASSETS_AND_CREDIT = 3;
}
