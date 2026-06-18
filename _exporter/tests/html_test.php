<?php
/**
 * tests/html_test.php — quick smoke test of HTML -> Markdown conversion (pages).
 * Run: php _exporter/tests/html_test.php
 */

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use XFFM\Html\Markdown;

$cases = [
    'inline' => "<b>bold</b> i <em>italic</em> te <u>under</u> i <s>strike</s>",
    'heading' => "<h2>Naslov</h2><p>paragraf teksta</p>",
    'link' => '<a href="https://example.com">klikni</a>',
    'link_bare' => '<a href="https://example.com"></a>',
    'link_hash' => '<a href="#" data-value="x">samo tekst</a>',
    'img' => '<img src="https://example.com/s.jpg" alt="opis">',
    'list' => "<ul><li>prvi</li><li>drugi</li></ul>",
    'list_ordered' => "<ol><li>jedan</li><li>dva</li></ol>",
    'blockquote' => "<blockquote>citat</blockquote>",
    'code_inline' => "tekst <code>x = 1</code> kraj",
    'pre' => "<pre>red1\nred2</pre>",
    'table' => "<table><tr><th>A</th><th>B</th></tr><tr><td>1</td><td>2</td></tr></table>",
    'hr' => "gore<hr>dolje",
    'script_dropped' => "tekst<script>alert(1)</script>kraj",
    'style_dropped' => "<style>.x{color:red}</style>vidljivo",
    'ad_dropped' => '<ins class="adsbygoogle"></ins>sadrzaj',
    'xf_tag_dropped' => 'tekst<xf:widgetpos id="sidebar" />kraj',
    'audio_lost' => '<audio controls><source src="a.mp3"></audio>',
    'iframe_youtube' => '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>',
    'iframe_other' => '<iframe src="https://example.com/x"></iframe>',
    'curly_template' => 'Pozdrav {$user.username}!',
    'entities' => "a &amp; b &lt;tag&gt; \"nav\"",
    'markdown_escape' => "doslovno *zvjezdice* i _donja_ crta i [zagrada]",
    'empty' => "",
];

$md = new Markdown();
foreach ($cases as $name => $html) {
    $res = $md->convert($html);
    echo "### {$name}\n";
    echo "IN : " . str_replace("\n", "\\n", $html) . "\n";
    echo "OUT: " . str_replace("\n", "\\n", $res['markdown']) . "\n";
    if (!empty($res['audit'])) {
        $tags = array_map(static fn($a) => $a['tag'], $res['audit']);
        echo "AUDIT: " . implode(', ', $tags) . "\n";
    }
    echo "\n";
}
