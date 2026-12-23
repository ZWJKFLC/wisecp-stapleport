<?php
declare(strict_types=1);

use Stapleport\Wise\Ledger;
use Stapleport\Wise\Remote;

if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/transport.php';

class PaymentGatewayModule
{
    public array $config;
    public array $lang = [];
    public int $checkout_id = 1;
    public float $amount = 1.00;
    public function checkout_total(): float {return $this->amount;}
    public function checkout_currency(): int {return 4;}
    public function cid_convert_code($id = 0): string {return $id === 4 ? 'USD' : '';}
}

$dir = sys_get_temp_dir() . '/wisecp-test-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir) {
    foreach (glob($dir . '/orders.sqlite*') as $file) unlink($file);
    rmdir($dir);
});
$_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__);
putenv('SP_WISECP_DIR=' . $dir);
$root = $argv[1] ?? dirname(__DIR__);
$module = $root . '/coremio/modules/Payment/Stapleport';
require $module . '/Stapleport.php';
$count = 0;
function expect(bool $condition, string $name): void
{
    global $count;
    if (!$condition) throw new RuntimeException($name);
    ++$count;
}
function denied(callable $do): void
{
    try {
        $do();
    } catch (RuntimeException $error) {
        expect(!($error instanceof PDOException), 'unexpected database error');
        return;
    }
    throw new RuntimeException('Expected rejection');
}
function expire(PDO $db, int $id, int $ago): void
{
    $old = $db->query('SELECT invoice FROM attempts WHERE checkout=' . $id)->fetchColumn();
    $i = json_decode($old, true, 16, JSON_THROW_ON_ERROR);
    $i['expires'] = time() - $ago;
    $i['expiry'] = $i['expires'] * 1000;
    $i['created'] = $i['expiry'] - 600000;
    Remote::$order['expires_at']['ms'] = $i['expiry'];
    Remote::$order['created_at']['ms'] = $i['created'];
    Remote::$order['status'] = 'expired';
    $db->prepare('UPDATE attempts SET invoice=? WHERE checkout=?')->execute([json_encode($i),$id]);
}

$db = new PDO('sqlite:' . $dir . '/orders.sqlite');
$db->exec('CREATE TABLE attempts (
    checkout INTEGER PRIMARY KEY, cap TEXT UNIQUE NOT NULL, channel TEXT UNIQUE NOT NULL,
    treasury TEXT NOT NULL, amount TEXT NOT NULL, created INTEGER NOT NULL,
    invoice TEXT, order_id TEXT UNIQUE, wallet TEXT UNIQUE,
    state TEXT NOT NULL DEFAULT "new", checked INTEGER NOT NULL DEFAULT 0)');
$treasury = '0x'.str_repeat('1',40);
$other = '0x'.str_repeat('9',40);
$old = str_repeat('b',64);
$db->prepare('INSERT INTO attempts(checkout,cap,channel,treasury,amount,created) VALUES(1,?,?,?,?,?)')
   ->execute([$old,str_repeat('a',32),$treasury,'1.00',time()]);
$ledger = new Ledger();
expect($ledger->open(1,'1.00',$treasury) === $old, 'keep 0.1.0 unopened link');
$new = $ledger->open(1,'1.01',$treasury);
expect($new !== $old && (new Ledger())->open(1,'1.01',$treasury) === $new, 'change before opening and restart');
denied(fn() => $ledger->status($old));
$db->exec('UPDATE attempts SET created=created-901');
denied(fn() => $ledger->status($new));
$cap = $ledger->open(1,'1.01',$treasury);
expect($cap !== $new, 'unused expiry refresh');
$cap = $ledger->open(1,'1.00',$treasury);
expect($ledger->status($cap)['state'] === 'pending', 'first issue');
denied(fn() => $ledger->open(1,'1.00',$other));
$view = (new Ledger())->status($cap);
expect($view['state'] === 'review' && $view['invoice']['address'] === null, 'changed terms hide old address');
expire($db,1,5);
denied(fn() => $ledger->open(1,'1.00',$other));
expire($db,1,180);
Remote::$stale = true;
denied(fn() => $ledger->open(1,'1.00',$other));
Remote::$stale = false;
Remote::$failRpc = true;
denied(fn() => $ledger->open(1,'1.00',$other));
Remote::$failRpc = false;
Remote::$omit = true;
$reset = $ledger->open(1,'1.00',$other);
expect($cap !== $reset, 'verified zero after expiry');
denied(fn() => $ledger->status($cap));
expect($db->query('SELECT count(*) FROM archived_attempts')->fetchColumn() === 4, 'all rotated links archived');
denied(fn() => $ledger->status($reset));
Remote::$seq++;
Remote::$omit = false;
expect($ledger->status($reset)['state'] === 'pending', 'fresh independent channel');
Remote::$live = '1';
Remote::$failRpc = true;
expect($ledger->status($reset)['state'] === 'unavailable', 'RPC outage');
Remote::$live = '0';
Remote::$failRpc = false;
expect((new Ledger())->status($reset)['state'] === 'confirming', 'API observation survives regression');
expire($db,1,180);
denied(fn() => $ledger->open(1,'1.01',$treasury));
expect($ledger->status($reset)['state'] === 'review', 'partial then zero never reset');
Remote::$seq++;
$opened = $ledger->open(2,'1.00',$treasury);
$ledger->status($opened);
Remote::$received = '1';
Remote::$failApi = true;
expect($ledger->status($opened)['invoice']['address'] === null, 'API outage hides address');
Remote::$received = '0';
Remote::$failApi = false;
expect($ledger->status($opened)['state'] === 'confirming', 'RPC observation survives regression');
Remote::$live = Remote::$received = '1000000000000000000';
expect($ledger->status($opened)['state'] === 'test_paid', 'exact simulated amount');
expect($ledger->status($opened)['invoice']['address'] === null, 'paid snapshot');
denied(fn() => $ledger->open(2,'2.00',$treasury));
denied(fn() => $ledger->open(3,'100.00',$treasury));
$gateway = new Stapleport();
$gateway->config = require $module . '/config.php';
expect($gateway->config['meta']['version'] === '0.1.1', 'module version');
$gateway->config['settings']['treasury'] = $treasury;
$gateway->checkout_id = 3;
$params = ['checkout_id'=>3,'currency'=>'USD','currency_id'=>4,'amount'=>1.00];
expect(str_contains($gateway->area($params),'/stapleport-test/checkout.html#'), 'host link');
expect($gateway->area(['currency'=>'EUR'] + $params) === '', 'unsupported currency');
expect($gateway->area(['checkout_id'=>4] + $params) === '', 'wrong host order');
expect($gateway->area(['amount'=>1.01] + $params) === '', 'amount mismatch');
$gateway->checkout_id = 2;
$gateway->amount = 1.01;
$gateway->lang = require $module . '/lang/en.php';
expect(str_contains($gateway->area(['checkout_id'=>2,'amount'=>1.01] + $params), 'Test checkout changed.'), 'changed checkout message');
expect($gateway->callback()['status'] === 'error', 'no settlement');
echo "$count checks passed\n";
