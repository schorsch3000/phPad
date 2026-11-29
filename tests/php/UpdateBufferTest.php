<?php

declare(strict_types=1);

namespace Phpad\Tests;

use PHPUnit\Framework\TestCase;

/**
 * UpdateBuffer needs APCu, which is off in the CLI by default and cannot be switched on at runtime:
 * each case runs in its own PHP process with apc.enable_cli=1.
 */
final class UpdateBufferTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (!function_exists('apcu_enabled')) {
            self::markTestSkipped('APCu is not installed');
        }
        $this->dir = sys_get_temp_dir() . '/phpad-buffer-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    /**
     * Runs $code with a PadStore ($pads, buffered), its PDO ($db) and an unbuffered view ($stored) of the same file.
     */
    private function php(string $code): mixed
    {
        $prelude = 'require ' . var_export(__DIR__ . '/../../app/src/bootstrap.php', true) . ';'
            . '$file = ' . var_export("{$this->dir}/phpad.sqlite", true) . ';'
            . '$db = Phpad\Db::open($file, ' . var_export(__DIR__ . '/../../app/migrations', true) . ', persistent: false);'
            . '$pads = new Phpad\PadStore($db, Phpad\UpdateBuffer::forDatabase($file, 0.2));'
            . '$stored = new Phpad\PadStore($db);'
            . '$config = Phpad\Config::fromArray(["access" => "public", "server_secret" => str_repeat("x", 32)]);';
        exec('php -d apc.enable_cli=1 -r ' . escapeshellarg($prelude . $code) . ' 2>&1', $out, $status);
        self::assertSame(0, $status, implode("\n", $out));
        return json_decode(implode("\n", $out), true);
    }

    public function testUpdatesAreServedFromTheBufferAndWrittenOnFlush(): void
    {
        $r = $this->php(<<<'PHP'
            $id = $pads->create(1);
            $first = $stored->appendUpdate($id, 'stored', 1);             // before the buffer existed
            [$a, $b] = $pads->appendUpdates($id, ['one', 'two'], 2);
            $before = count($stored->load($id)['updates']);
            $loaded = array_map(fn($u) => base64_decode($u['data']), $pads->load($id)['updates']);
            $after = array_column($pads->load($id, $a)['updates'], 'seq');
            Phpad\UpdateBuffer::forDatabase($file, 0.2)->flush($db);
            $flushed = array_map(fn($u) => base64_decode($u['data']), $stored->load($id)['updates']);
            echo json_encode([$a > $first, $b === $a + 1, $before, $loaded, $after === [$b], $flushed, $pads->load($id)['updates'] === $stored->load($id)['updates']]);
            PHP);
        self::assertSame([true, true, 1, ['stored', 'one', 'two'], true, ['stored', 'one', 'two'], true], $r);
    }

    public function testAFlushStoresOneRowPerPad(): void
    {
        $r = $this->php(<<<'PHP'
            $a = $pads->create(1);
            $b = $pads->create(1);
            $seqs = [];
            foreach (['a1', 'b1', 'a2', 'a3', 'b2'] as $u) {
                $seqs[$u] = $pads->appendUpdates($u[0] === 'a' ? $a : $b, [$u], 1)[0];
            }
            Phpad\UpdateBuffer::forDatabase($file, 0.2)->flush($db);
            $rows = (int) $db->query('SELECT count(*) FROM updates')->fetchColumn();
            $loaded = fn($id) => array_map(fn($u) => [$u['seq'], base64_decode($u['data'])], $stored->load($id)['updates']);
            echo json_encode([$rows, $loaded($a) === [[$seqs['a1'], 'a1'], [$seqs['a2'], 'a2'], [$seqs['a3'], 'a3']], $loaded($b) === [[$seqs['b1'], 'b1'], [$seqs['b2'], 'b2']]]);
            PHP);
        self::assertSame([2, true, true], $r);
    }

    public function testExistsIsRememberedUntilThePadIsDeleted(): void
    {
        $r = $this->php(<<<'PHP'
            $cached = new Phpad\PadStore($db, null, Phpad\PadStore::cacheFor($file));
            $id = $cached->create(1);
            $before = $cached->exists($id);
            // renamed behind the store's back: the next answer can only come from APCu
            $db->prepare('UPDATE pads SET id = ? WHERE id = ?')->execute([str_repeat('z', 22), $id]);
            $remembered = $cached->exists($id);
            $db->prepare('UPDATE pads SET id = ? WHERE id = ?')->execute([$id, str_repeat('z', 22)]);
            $cached->delete($id);
            echo json_encode([$before, $remembered, $cached->exists($id), $cached->exists(str_repeat('q', 22))]);
            PHP);
        self::assertSame([true, true, false, false], $r);
    }

    public function testCheckpointsAndDeletesFlushFirst(): void
    {
        $r = $this->php(<<<'PHP'
            $id = $pads->create(1);
            [$seq] = $pads->appendUpdates($id, ['one'], 1);
            // the checkpoint covers a buffered update: it must be stored for the check, then deleted
            $pads->addCheckpoint($id, $seq, 'STATE', 'text', 'auto', 2, $config);
            $afterCheckpoint = $stored->load($id);
            $gone = $pads->create(1);
            $pads->appendUpdates($gone, ['x'], 1);
            $pads->delete($gone);
            Phpad\UpdateBuffer::forDatabase($file, 0.2)->flush($db);
            echo json_encode([$afterCheckpoint['checkpoint']['upto_seq'] === $seq, $afterCheckpoint['updates'], $stored->exists($gone), $pads->load($gone)['updates']]);
            PHP);
        self::assertSame([true, [], false, []], $r);
    }

    public function testUpdatesOfAPadDeletedBeforeTheFlushAreDropped(): void
    {
        $r = $this->php(<<<'PHP'
            $id = $pads->create(1);
            $pads->appendUpdates($id, ['x'], 1);
            $db->prepare('DELETE FROM pads WHERE id = ?')->execute([$id]);  // without the store's flush
            Phpad\UpdateBuffer::forDatabase($file, 0.2)->flush($db);
            echo json_encode((int) $db->query('SELECT count(*) FROM updates')->fetchColumn());
            PHP);
        self::assertSame(0, $r);
    }

    public function testFlushSoonWritesAfterTheInterval(): void
    {
        $r = $this->php(<<<'PHP'
            $id = $pads->create(1);
            $pads->appendUpdates($id, ['one'], 1);
            $t = microtime(true);
            $pads->flushSoon();
            echo json_encode([count($stored->load($id)['updates']), microtime(true) - $t >= 0.15]);
            PHP);
        self::assertSame([1, true], $r);
    }

    public function testNumbersAreNeverReusedAfterTheBufferWasLost(): void
    {
        $r = $this->php(<<<'PHP_WRAP'
            $id = $pads->create(1);
            [$lost] = $pads->appendUpdates($id, ['lost'], 1);  // never flushed
            apcu_clear_cache();                                  // like a PHP-FPM restart
            [$next] = $pads->appendUpdates($id, ['next'], 1);
            echo json_encode($next > $lost);
            PHP_WRAP);
        self::assertTrue($r);
    }

    public function testRequestsWithoutWaitingUpdatesDoNotWait(): void
    {
        $r = $this->php(<<<'PHP'
            $id = $pads->create(1);
            $t = microtime(true);
            $pads->flushSoon();                       // nothing buffered: returns at once
            $idle = microtime(true) - $t;
            $pads->appendUpdates($id, ['one'], 1);
            $pads->flushSoon();                       // e.g. the next health check: writes it back
            $t = microtime(true);
            $pads->flushSoon();                       // and then nothing is waiting any more
            echo json_encode([$idle < 0.1, count($stored->load($id)['updates']), microtime(true) - $t < 0.1]);
            PHP);
        self::assertSame([true, 1, true], $r);
    }

    public function testFlushNowWritesAtOnce(): void
    {
        $r = $this->php(<<<'PHP_WRAP'
            $id = $pads->create(1);
            $pads->appendUpdates($id, ['one'], 1);
            $t = microtime(true);
            $pads->flushNow();                        // what X-Phpad-Flush does, before PHP-FPM stops
            echo json_encode([count($stored->load($id)['updates']), microtime(true) - $t < 0.1]);
            PHP_WRAP);
        self::assertSame([1, true], $r);
    }

    public function testACheckpointMayCoverUpdatesAppendedAfterItsFlush(): void
    {
        $r = $this->php(<<<'PHP'
            $id = $pads->create(1);
            // what happens between the checkpoint's flush and its transaction: another request appends
            $buffer = Phpad\UpdateBuffer::forDatabase($file, 0.2);
            [$seq] = $buffer->append($db, $id, ['one'], 1);
            $before = $buffer->newest($id);
            $pads->addCheckpoint($id, $seq, 'STATE', 'text', 'auto', 2, $config);
            echo json_encode([$before === $seq, $pads->load($id)['checkpoint']['upto_seq'] === $seq, $pads->load($id)['updates'], $buffer->newest($id)]);
            PHP);
        self::assertSame([true, true, [], 0], $r);
    }

    public function testBufferedUpdatesStayVisibleAndAreWrittenIfTheCounterIsLost(): void
    {
        $r = $this->php(<<<'PHP'
            $id = $pads->create(1);
            $pads->appendUpdates($id, ['one'], 1);
            foreach (new APCUIterator('/:committed$/') as $key => $_) {
                apcu_delete($key);                    // evicted, the entry is still there
            }
            $visible = count($pads->load($id)['updates']);
            $pads->flushSoon();
            echo json_encode([$visible, count($stored->load($id)['updates'])]);
            PHP);
        self::assertSame([1, 1], $r);
    }

    /**
     * After the counter is lost, the next append rebuilds it from sqlite_sequence: its number must again be
     * above everything handed out, and the normal scheduled flush must still write it (git-bug 530e17d).
     */
    public function testAfterTheCounterIsLostTheNextAppendAndFlushWorkAsUsual(): void
    {
        $r = $this->php(<<<'PHP'
            $id = $pads->create(1);
            $seen = fn() => array_map(fn($u) => [$u['seq'], base64_decode($u['data'])], $pads->load($id)['updates']);
            $written = fn() => array_map(fn($u) => base64_decode($u['data']), $stored->load($id)['updates']);
            $steps = [];
            [$a] = $pads->appendUpdates($id, ['A'], 1);
            foreach (new APCUIterator('/:committed$/') as $key => $_) {
                apcu_delete($key);                    // evicted, the entry is still there
            }
            $steps['lost'] = [$seen(), $written()];
            Phpad\UpdateBuffer::forDatabase($file, 0.2)->flush($db);
            $steps['flushed'] = [$seen(), $written()];
            [$b] = $pads->appendUpdates($id, ['B'], 2);
            $steps['appended'] = [$seen(), $written()];
            $pads->flushSoon();                       // the normal scheduled flush (waits one interval)
            $steps['scheduled'] = [$seen(), $written()];
            echo json_encode(['a' => $a, 'b' => $b, 'steps' => $steps]);
            PHP);
        ['a' => $a, 'b' => $b, 'steps' => $steps] = $r;
        self::assertGreaterThan($a, $b, 'B got a number above A');
        self::assertSame([[$a, 'A']], $steps['lost'][0], 'A stays visible after the counter is lost');
        self::assertSame([], $steps['lost'][1]);
        self::assertSame([[[$a, 'A']], ['A']], $steps['flushed']);
        self::assertSame([[[$a, 'A'], [$b, 'B']], ['A']], $steps['appended'], 'B visible, not yet written');
        self::assertSame([[[$a, 'A'], [$b, 'B']], ['A', 'B']], $steps['scheduled'], 'written by the scheduled flush');
    }
}
