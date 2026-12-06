<?php

declare(strict_types=1);

namespace WCPOS\WooCommercePOS\PayPalReader\Server;

/** The extension's place on Pro's payments base. */
final class Registration {
    // First Pro release with wcpos_pro_complete_order(), which process_payment completes through.
    public const REQUIRED_PRO_VERSION = '2.0.9';
}
