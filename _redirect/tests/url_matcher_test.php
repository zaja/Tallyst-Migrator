<?php

// Plain PHP test, no framework: php tests/url_matcher_test.php

declare(strict_types=1);

require __DIR__ . '/../src/UrlMatcher.php';

$cases = [
    // [path, query, old folders, expected]
    ['/threads/title.123/', '', [], ['type' => 'thread', 'id' => 123]],
    ['/threads/123/', '', [], ['type' => 'thread', 'id' => 123]],
    ['/threads/v1.2-released.123/page-4', '', [], ['type' => 'thread', 'id' => 123, 'page' => 4]],
    ['/threads/title.123/post-456', '', [], ['type' => 'post', 'id' => 456]],
    ['/posts/456/', '', [], ['type' => 'post', 'id' => 456]],
    ['/goto/post', 'id=456', [], ['type' => 'post', 'id' => 456]],
    ['/index.php', 'threads/title.123/', [], ['type' => 'thread', 'id' => 123]],
    ['/forums/name.12/', '', [], ['type' => 'node', 'id' => 12]],
    ['/forums/name.12/page-3', '', [], ['type' => 'node', 'id' => 12]],
    ['/forums/12/', '', [], ['type' => 'node', 'id' => 12]],
    ['/forums/tractors/', '', [], ['type' => 'node', 'name' => 'tractors']],
    ['/categories/name.5/', '', [], ['type' => 'node', 'id' => 5]],
    ['/members/name.34/', '', [], ['type' => 'member', 'id' => 34]],
    ['/attachments/photo-jpg.78/', '', [], ['type' => 'attachment', 'id' => 78]],
    ['/pages/about/', '', [], ['type' => 'page', 'name' => 'about']],
    ['/showthread.php', 't=9', [], ['type' => 'thread', 'id' => 9]],
    ['/showthread.php', 'p=8', [], ['type' => 'post', 'id' => 8]],
    // the old forum lived in a folder
    ['/community/threads/title.123/', '', ['/community'], ['type' => 'thread', 'id' => 123]],
    ['/community/index.php', 'threads/title.123/', ['/community'], ['type' => 'thread', 'id' => 123]],
    ['/community/showthread.php', 't=9', ['/community'], ['type' => 'thread', 'id' => 9]],
    ['/community/', '', ['/community'], ['type' => 'home']],
    ['/community', '', ['/community'], ['type' => 'home']],
    ['/threads/title.123/', '', ['/community'], ['type' => 'thread', 'id' => 123]],
    ['/community-news/threads/a.1/', '', ['/community'], null],
    ['/community/threads/title.123/', '', [], null],
    // Flarum's own pages are never touched
    ['/', '', [], null],
    ['/', 'q=threads', [], null],
    ['/d/123-title', '', ['/community'], null],
    ['/u/name', '', [], null],
    ['/t/tractors', '', [], null],
    ['/forums/', '', [], null],
];

$matcher = new Tallyst\XfRedirect\UrlMatcher();
$failed = 0;
foreach ($cases as [$path, $query, $folders, $expected]) {
    $actual = $matcher->match($path, $query, $folders);
    if ($actual !== $expected) {
        $failed++;
        echo "FAIL $path?$query\n  expected " . json_encode($expected) . "\n  actual   " . json_encode($actual) . "\n";
    }
}
echo count($cases) - $failed . '/' . count($cases) . " passed\n";
exit($failed === 0 ? 0 : 1);
