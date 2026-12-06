<?php
/**
 * Loads the plugin file with only the WordPress hook surface, then runs its plugins_loaded callbacks.
 *
 * Usage: php bootstrap-gate.php <pro>
 *   none    WCPOS Pro is not active (no wcpos_pro_requires())
 *   old     WCPOS Pro is active but older than the extension requires
 *   ok      WCPOS Pro satisfies the requirement
 * Prints {"hooks":array,"plugins_loaded_priority":int,"notice":string,"gateway_registered":bool,"required":string|null} as JSON.
 */

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

$GLOBALS['prwc_pro'] = (string) ($argv[1] ?? 'none');
$GLOBALS['prwc_hooks'] = [];
$GLOBALS['prwc_filters'] = [];
$GLOBALS['prwc_required'] = null;

class WC_Payment_Gateway {}

function add_action($name, $callback, $priority = 10): void { $GLOBALS['prwc_hooks'][] = [$name, $callback, $priority]; }
function add_filter($name, ...$args): void { $GLOBALS['prwc_filters'][] = $name; }
function esc_html__($text, $domain = null) { return $text; }
function __($text, $domain = null) { return $text; }
if ($GLOBALS['prwc_pro'] !== 'none') {
    function wcpos_pro_requires(string $min_version, string $plugin_file = ''): bool {
        $GLOBALS['prwc_required'] = $min_version;
        return $GLOBALS['prwc_pro'] === 'ok';
    }
}

require __DIR__ . '/../../paypal-reader-for-woocommerce.php';

$priority = null;
foreach ($GLOBALS['prwc_hooks'] as [$name, $callback, $hook_priority]) {
    if ($name === 'plugins_loaded') {
        $priority = $hook_priority;
        $callback();
    }
}
ob_start();
foreach ($GLOBALS['prwc_hooks'] as [$name, $callback]) {
    if ($name === 'admin_notices' && $callback instanceof Closure) {
        $callback();
    }
}
$notice = (string) ob_get_clean();

echo json_encode([
    'hooks' => array_values(array_unique(array_column($GLOBALS['prwc_hooks'], 0))),
    'plugins_loaded_priority' => $priority,
    'notice' => $notice,
    'gateway_registered' => in_array('woocommerce_payment_gateways', $GLOBALS['prwc_filters'], true),
    'required' => $GLOBALS['prwc_required'],
]);
