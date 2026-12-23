<?php
declare(strict_types=1);

namespace Stapleport\Wise;

if (PHP_SAPI !== "cli") exit;

final class Remote
{
    public static int $seq = 1;
    public static array $order = [];
    public static array $change = [];
    public static string $received = '0';
    public static string $live = '0';
    public static bool $omit = false;
    public static bool $stale = false;
    public static bool $failApi = false;
    public static bool $failRpc = false;

    public static function json(string $url, array $opts): string
    {
        $body = $opts[CURLOPT_POSTFIELDS] ?? null;
        $chain = 78756;
        $hub = '0xc8e7104416d30bd58782d373ec59b4d4066fc8f1';
        $asset = '0x' . str_repeat('0',40);
        $wallet = '0x' . str_repeat((string)(self::$seq + 1),40);
        $path = str_repeat('3', 64);
        $hash = '0x' . str_repeat('4', 64);
        $api = 'https://api.stapleport.com/v1/';
        if ($url === $api . 'chains?project=imputations') {
            if (self::$failApi) throw new \RuntimeException('API unavailable');
            return json_encode(['success' => true, 'chains' => [[
                'chain_id' => $chain, 'source' => 'builtin', 'status' => 'active', 'contracts' => ['Imputations' => $hub]
            ]]]);
        }
        if ($url === $api . 'orders') {
            $data = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
            if ($data['token'] !== $asset || $data['expect_amount'] !== '1.00') throw new \LogicException('Unexpected amount/token');
            self::$order = [
                'id' => 'order' . self::$seq, 'path' => '0x' . $path, 'wallet_address' => $wallet, 'status' => 'pending',
                'token' => ['address' => $asset, 'decimals' => 18, 'is_native' => true],
                'created_at' => ['ms' => time() * 1000], 'expires_at' => ['ms' => time() * 1000 + 600000],
                'expect_amount' => '1000000000000000000', 'received_base' => '0'
            ] + $data;
            return json_encode(['success' => true, 'order' => self::$order]);
        }
        if ($url === $api . 'orders/order' . self::$seq . '?fresh=1') {
            if (self::$failApi) throw new \RuntimeException('API unavailable');
            return json_encode(['success' => true, 'order' => self::$change + (self::$omit ? [] : ['live_received' => self::$live]) + self::$order]);
        }
        if ($url !== 'https://rpc-test.stapleport.com') {
            throw new \LogicException('Unexpected endpoint');
        }
        if (self::$failRpc) throw new \RuntimeException('RPC unavailable');
        $word = static fn($s) => str_pad($s, 64, '0', STR_PAD_LEFT);
        $received = dechex((int)self::$received);
        $output = '0x' . implode('', array_map($word, [
            '20', '1', '20', '40', $received, '1', $path, substr($asset, 2), substr($wallet, 2), '0', $received, $received
        ]));
        $results = [];
        foreach (json_decode($body, true, 16, JSON_THROW_ON_ERROR) as $call) {
            $params = $call['params'];
            $result = match ($call['method']) {
                'eth_chainId' => '0x' . dechex($chain),
                'web3_sha3' => '0x' . $path,
                'eth_getBlockByNumber' => [
                    'number' => $params[0] === 'finalized' ? (self::$received === '0' ? '0x1' : '0x2') : $params[0],
                    'hash' => $hash, 'timestamp' => '0x' . dechex(time() - (self::$stale ? 3600 : 0))
                ],
                'eth_getCode' => '0x01',
                'eth_call' => match (substr($params[0]['data'], 0, 10)) {
                    '0xe51a9fea' => '0x' . $word('1'),
                    '0x313ce567' => '0x' . $word('12'),
                    '0xe79bd9dd' => '0x' . $word(substr($wallet, 2)),
                    '0x25b9516b' => $output
                }
            };
            $results[] = ['id' => $call['id'], 'jsonrpc' => '2.0', 'result' => $result];
        }
        return json_encode($results);
    }
}

function curl_init(string $url): object
{
    return (object)['url' => $url, 'opts' => []];
}

function curl_setopt_array(object $ch, array $opts): void
{
    $ch->opts = $opts;
}

function curl_setopt(object $ch, int $key, string $value): void
{
    $ch->opts[$key] = $value;
}

function curl_exec(object $ch): string|bool
{
    $json = Remote::json($ch->url, $ch->opts);
    if (isset($ch->opts[CURLOPT_WRITEFUNCTION])) {
        return $ch->opts[CURLOPT_WRITEFUNCTION]($ch, $json) === strlen($json);
    }
    return $json;
}

function curl_getinfo(object $ch, int $key): int
{
    return 200;
}
