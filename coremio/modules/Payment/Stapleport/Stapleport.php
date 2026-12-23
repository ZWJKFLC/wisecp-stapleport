<?php
declare(strict_types=1);

use Stapleport\Wise\Ledger;

require_once __DIR__ . '/Ledger.php';

class Stapleport extends PaymentGatewayModule
{
    public function config_fields()
    {
        return ['treasury' => [
            'name' => $this->lang['treasury'] ?? 'Public test treasury address',
            'type' => 'text',
            'value' => $this->config['settings']['treasury'] ?? '',
            'placeholder' => '0x…',
        ]];
    }

    public function area($params = [])
    {
        try {
            $id = filter_var($params['checkout_id'] ?? null, FILTER_VALIDATE_INT);
            $amount = $this->checkout_total();
            if (!$id || $id < 1 || $id !== (int)$this->checkout_id ||
                !is_finite($amount) || $amount <= 0 || $amount >= 100 ||
                (float)number_format($amount, 2, '.', '') !== $amount ||
                !is_numeric($params['amount'] ?? null) || (float)$params['amount'] !== $amount ||
                ($params['currency'] ?? '') !== 'USD' ||
                $this->checkout_currency() !== (int)($params['currency_id'] ?? 0) ||
                $this->cid_convert_code($this->checkout_currency()) !== 'USD' ||
                !empty($this->config['settings']['force_convert_to'])) {
                return '';
            }
            $cap = (new Ledger())->open($id, number_format($amount, 2, '.', ''), $this->config['settings']['treasury'] ?? '');
            $label = htmlspecialchars($this->lang['open'] ?? 'Try free USDSP · no settlement', ENT_QUOTES, 'UTF-8');
            return '<a class="btn btn-primary" target="_blank" rel="noopener noreferrer" href="/stapleport-test/checkout.html#'
                . $cap . '">' . $label . '</a>';
        } catch (Stapleport\Wise\CheckoutPaused) {
            return '<p>' . htmlspecialchars($this->lang['paused'] ?? 'Test checkout changed. Check the earlier test transfer before retrying.',
                ENT_QUOTES, 'UTF-8') . '</p>';
        } catch (Throwable) {
            return '';
        }
    }

    public function callback()
    {
        return ['status' => 'error', 'message' => 'Test payments cannot settle a checkout.'];
    }
}
