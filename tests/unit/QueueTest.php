<?php

declare(strict_types=1);

use SslPlugin\DirectAdmin\JsonFile;
use SslPlugin\DirectAdmin\Queue;

return [
    'queue: events of one user become one entry, flags merged' => static function (): void {
        $queue = new Queue(tempDir() . '/queue.json');
        $queue->add('u1', ['sites' => true], 10, 1000);
        $queue->add('u1', ['look' => ['shop.example.tld']], 60, 1001);
        $queue->add('u1', ['look' => ['shop.example.tld', 'Blog.Example.tld']], 60, 1002);
        $queue->add('u2', [], 0, 1002);
        same(['u2'], $queue->due(1002), 'only u2 is due at once');
        $entry = $queue->take('u1', 1062);
        same(true, $entry['sites']);
        same(['shop.example.tld', 'blog.example.tld'], $entry['look']);
        same(1062, $entry['due'], 'the latest delay counts');
        same(null, $queue->take('u1', 1062), 'taken once');
    },
    'queue: a burst never holds the first event back longer than MAX_WAIT' => static function (): void {
        $queue = new Queue(tempDir() . '/queue.json');
        for ($t = 0; $t < 1000; $t += 30) {
            $queue->add('u1', ['look' => ['a' . $t . '.tld']], 60, 5000 + $t);
        }
        same(5000 + Queue::MAX_WAIT, $queue->next());
        same(20, count((array)$queue->take('u1', 5000 + Queue::MAX_WAIT)['look']), 'at most 20 slots kept');
        check($queue->isEmpty(), 'empty after take');
    },
    'queue: an entry is not taken before it is due' => static function (): void {
        $queue = new Queue(tempDir() . '/queue.json');
        $queue->add('u1', ['sites' => true], 60, 100);
        same(null, $queue->take('u1', 159));
        same(['u1'], $queue->due(160));
        check($queue->take('u1', 160) !== null, 'due at 160');
    },
    'queue: wrong users and slots never get in' => static function (): void {
        $queue = new Queue(tempDir() . '/queue.json');
        $queue->add('../root', ['sites' => true]);
        $queue->add('Root', ['sites' => true]);
        $queue->add('u1', ['look' => ['a b', '../x', "x\ny", 'ok.tld']], 0, 1);
        same(['u1'], $queue->due(10));
        same(['ok.tld'], $queue->take('u1', 10)['look']);
    },
    'queue: a gone user is kept as gone' => static function (): void {
        $queue = new Queue(tempDir() . '/queue.json');
        $queue->add('u1', ['sites' => true], 10, 1);
        $queue->add('u1', ['gone' => true], 0, 2);
        same(true, $queue->take('u1', 11)['gone']);
    },
    'queue: events from many processes at once are all kept' => static function (): void {
        $file = tempDir() . '/queue.json';
        together(8, 'for ($i = 0; $i < 20; $i++) { (new SslPlugin\DirectAdmin\Queue(' . var_export($file, true) . '))->add("u" . $argv[1], ["look" => ["s" . $i . ".tld"]], 0); }');
        $queue = new Queue($file);
        same(8, count($queue->due(time() + 1)), 'one entry per user');
        same(20, count((array)$queue->take('u3', time() + 1)['look']), 'every slot of a user');
    },
    'json file: written whole, 0600, nothing left behind' => static function (): void {
        $dir  = tempDir();
        $file = new JsonFile($dir . '/state.json');
        check($file->write(['a' => 1]), 'written');
        same(['a' => 1], $file->read());
        same('0600', substr(sprintf('%o', fileperms($dir . '/state.json')), -4));
        same(['state.json'], array_values(array_diff(scandir($dir), ['.', '..'])), 'no temporary file left');
        same([], (new JsonFile($dir . '/none.json'))->read());
        check(!(new JsonFile($dir . '/no/such/state.json'))->write([]), 'no folder: not written');
    },
    'json file: a nested lock on the same file does not wait for itself' => static function (): void {
        $file = new JsonFile(tempDir() . '/state.json');
        same(2, $file->locked(static fn (): int => $file->locked(static fn (): int => 2)));
    },
    'json file: read-change-write from many processes loses nothing' => static function (): void {
        $path = tempDir() . '/count.json';
        together(6, '$f = new SslPlugin\DirectAdmin\JsonFile(' . var_export($path, true) . '); for ($i = 0; $i < 25; $i++) { $f->locked(static function () use ($f): void { $d = $f->read(); $d["n"] = ($d["n"] ?? 0) + 1; usleep(200); $f->write($d); }); }');
        same(150, (new JsonFile($path))->read()['n']);
    },
];
