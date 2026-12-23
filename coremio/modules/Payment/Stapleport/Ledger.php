<?php
declare(strict_types=1);

namespace Stapleport\Wise;

use PDO;
use RuntimeException;

require_once __DIR__ . '/Collect.php';

final class CheckoutPaused extends RuntimeException {}

final class Ledger
{
    private PDO $db;

    public function __construct()
    {
        $path = getenv('SP_WISECP_DIR');
        $root = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
        if (!$path || realpath($path) !== $path || !is_dir($path) || (fileperms($path) & 0077) ||
            ($root && str_starts_with($path . '/', $root . '/'))) {
            throw new RuntimeException('A private storage directory is required.');
        }
        $this->db = new PDO('sqlite:' . $path . '/orders.sqlite', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5,
        ]);
        $this->db->exec('CREATE TABLE IF NOT EXISTS attempts (
            checkout INTEGER PRIMARY KEY, cap TEXT UNIQUE NOT NULL, channel TEXT UNIQUE NOT NULL,
            treasury TEXT NOT NULL, amount TEXT NOT NULL, created INTEGER NOT NULL,
            invoice TEXT, order_id TEXT UNIQUE, wallet TEXT UNIQUE,
            state TEXT NOT NULL DEFAULT "new", checked INTEGER NOT NULL DEFAULT 0
        )');
        $this->db->exec('CREATE TABLE IF NOT EXISTS archived_attempts (
            checkout INTEGER NOT NULL, cap TEXT PRIMARY KEY, order_id TEXT UNIQUE, wallet TEXT UNIQUE,
            archived INTEGER NOT NULL, snapshot TEXT NOT NULL
        )');
    }

    private function atomic(callable $work): mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $work();
            $this->db->exec('COMMIT');
            return $result;
        } catch (\Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
    }

    public function open(int $id, string $amount, string $treasury): string
    {
        if ($id < 1 || !preg_match('/^(?:0|[1-9][0-9]?)\.[0-9]{2}$/D', $amount) || $amount === '0.00'
            || !Collect::valid_treasury($treasury)) {
            throw new RuntimeException('Invalid checkout.');
        }
        $treasury = strtolower($treasury);
        $cap = $this->atomic(function () use ($id, $amount, $treasury) {
            $query = $this->db->prepare('SELECT * FROM attempts WHERE checkout=?');
            $query->execute([$id]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $same = $row['amount'] === $amount && $row['treasury'] === $treasury;
                if ($row['state'] === 'new' && $row['invoice'] === null && $row['order_id'] === null && $row['wallet'] === null) {
                    if ($same && time() < $row['created'] + 900) {
                        return $row['cap'];
                    }
                } else {
                    $order = json_decode($row['invoice'], true, 16, JSON_THROW_ON_ERROR);
                    if (!$same && $row['state'] === 'pending') {
                        $this->writeState($row, 'paused');
                        $row['state'] = 'paused';
                    }
                    if (!in_array($row['state'], ['pending','paused','expired'], true) || time() < $order['expires'] + 120) {
                        return $same ? $row['cap'] : null;
                    }
                    $row['state'] = $this->inspect($row, $order);
                    $row['checked'] = time();
                    if ($row['state'] !== 'expired') {
                        return $same ? $row['cap'] : null;
                    }
                }
                $this->db->prepare('INSERT INTO archived_attempts (checkout,cap,order_id,wallet,archived,snapshot)
                    VALUES (?,?,?,?,?,?)')->execute([$id,$row['cap'],$row['order_id'],$row['wallet'],time(),json_encode($row, JSON_THROW_ON_ERROR)]);
                $this->db->prepare('DELETE FROM attempts WHERE cap=?')->execute([$row['cap']]);
            }
            $new = bin2hex(random_bytes(32));
            $this->db->prepare('INSERT INTO attempts (checkout,cap,channel,treasury,amount,created)
                VALUES (?,?,?,?,?,?)')->execute([$id, $new, bin2hex(random_bytes(16)), $treasury, $amount, time()]);
            return $new;
        });
        if (!$cap) {
            throw new CheckoutPaused('Review the older test transfer before retrying.');
        }
        return $cap;
    }

    public function status(string $cap): array
    {
        return $this->atomic(fn() => $this->refresh($cap));
    }

    private function writeState(array $row, string $state): void
    {
        $this->db->prepare('UPDATE attempts SET state=?,checked=? WHERE cap=?')->execute([$state, time(), $row['cap']]);
    }

    private function inspect(array $row, array $order): string
    {
        $seen = $row['state'] === 'confirming';
        try {
            $state = (new Collect())->check($order, static function () use (&$seen): void {
                $seen = true;
            });
        } catch (\Throwable) {
            if ($seen) {
                $this->writeState($row, 'confirming');
            }
            return 'unavailable';
        }
        if ($seen && in_array($state, ['pending','expired'], true)) {
            $state = $state === 'expired' ? 'review' : 'confirming';
        }
        if ($row['state'] === 'paused' && $state === 'pending') {
            $state = 'paused';
        }
        $this->writeState($row, $state);
        return $state;
    }

    private function refresh(string $cap): array
    {
        $query = $this->db->prepare('SELECT * FROM attempts WHERE cap=?');
        $query->execute([$cap]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('Unknown checkout.');
        }
        $collect = new Collect();
        $state = $row['state'];
        if ($state === 'new') {
            if (time() >= $row['created'] + 900) {
                throw new RuntimeException('Unused link expired.');
            }
            $order = $collect->create($row['treasury'], $row['channel'], $row['amount']);
            $prior = $this->db->prepare('SELECT 1 FROM archived_attempts WHERE order_id=? OR wallet=?');
            $prior->execute([$order['id'],$order['wallet']]);
            if ($prior->fetchColumn()) {
                throw new RuntimeException('Reused test order.');
            }
            $state = 'pending';
            $this->db->prepare('UPDATE attempts SET invoice=?,order_id=?,wallet=?,state=?,checked=? WHERE cap=?')
                ->execute([json_encode($order, JSON_THROW_ON_ERROR), $order['id'], $order['wallet'], $state, time(), $cap]);
        } else {
            $order = json_decode($row['invoice'], true, 16, JSON_THROW_ON_ERROR);
            if (in_array($state, ['pending','confirming','paused'], true)) {
                $state = $this->inspect($row, $order);
            }
            if ($state === 'paused') {
                $state = 'review';
            }
        }
        $invoice = [
            'id' => $order['id'], 'chainId' => 78756, 'symbol' => 'USDSP',
            'token' => '0x0000000000000000000000000000000000000000',
            'address' => $state === 'pending' ? $order['wallet'] : null, 'amount' => $order['amount'], 'expiresAt' => $order['expiry'],
        ];
        return ['state' => $state, 'invoice' => $invoice, 'rate' => $row['amount'] . ' USD · Test only'];
    }
}
