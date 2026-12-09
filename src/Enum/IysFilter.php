<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Enum;

/**
 * Turkish IYS (İleti Yönetim Sistemi) commercial consent filtering options for Netgsm SMS API v3.
 *
 * - {@see self::NONE}: Informational / transactional message (bypasses commercial consent filter).
 * - {@see self::BRAND}: Commercial message verified against brand-level (Marka) IYS consent.
 * - {@see self::RETAILER}: Commercial message verified against dealer/retailer-level (Bayi) IYS consent.
 * - {@see self::BRAND_AND_RETAILER}: Commercial message verified against both brand and retailer IYS consents.
 */
enum IysFilter: string
{
    case NONE = 'NONE';
    case BRAND = 'BRAND';
    case RETAILER = 'RETAILER';
    case BRAND_AND_RETAILER = 'BRAND_AND_RETAILER';
}
