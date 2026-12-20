<?php
declare(strict_types=1);

namespace Stapleport\Wise;

use PDO;
use RuntimeException;

require_once __DIR__ . '/Collect.php';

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
    }

    public function open(int $id, string $amount, string $treasury): string
    {
        if (!Collect::valid_treasury($treasury)) {
            throw new RuntimeException('Invalid treasury.');
        }
        $treasury = strtolower($treasury);
        $this->db->prepare('INSERT INTO attempts (checkout,cap,channel,treasury,amount,created)
            VALUES (?,?,?,?,?,?) ON CONFLICT(checkout) DO NOTHING')
            ->execute([$id, bin2hex(random_bytes(32)), bin2hex(random_bytes(16)), $treasury, $amount, time()]);
        $query = $this->db->prepare('SELECT cap FROM attempts WHERE checkout=? AND treasury=? AND amount=?');
        $query->execute([$id, $treasury, $amount]);
        $cap = $query->fetchColumn();
        if (!$cap) {
            throw new RuntimeException('Changed checkout.');
        }
        return $cap;
    }

    public function status(string $cap): array
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $this->refresh($cap);
            $this->db->exec('COMMIT');
            return $result;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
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
            if (time() > $row['created'] + 900) {
                throw new RuntimeException('Unused link expired.');
            }
            $order = $collect->create($row['treasury'], $row['channel'], $row['amount']);
            $state = 'pending';
            $this->db->prepare('UPDATE attempts SET invoice=?,order_id=?,wallet=?,state=?,checked=? WHERE cap=?')
                ->execute([json_encode($order, JSON_THROW_ON_ERROR), $order['id'], $order['wallet'], $state, time(), $cap]);
        } else {
            $order = json_decode($row['invoice'], true, 16, JSON_THROW_ON_ERROR);
            if (in_array($state, ['pending','confirming'], true) && time() > $row['checked'] + 1) {
                $state = $collect->check($order);
                $this->db->prepare('UPDATE attempts SET state=?,checked=? WHERE cap=?')
                    ->execute([$state, time(), $cap]);
            }
        }
        $invoice = [
            'id' => $order['id'], 'chainId' => 78756, 'symbol' => 'USDSP',
            'token' => '0x0000000000000000000000000000000000000000',
            'address' => $order['wallet'], 'amount' => $order['amount'], 'expiresAt' => $order['expiry'],
        ];
        return ['state' => $state, 'invoice' => $invoice, 'rate' => $row['amount'] . ' USD · Test only'];
    }
}
