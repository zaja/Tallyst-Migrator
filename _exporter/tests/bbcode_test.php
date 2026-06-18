<?php
/**
 * tests/bbcode_test.php — quick smoke test of BBCode -> Markdown conversion.
 * Run: php _exporter/tests/bbcode_test.php
 */

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use XFFM\Bbcode\Markdown;

$cases = [
    'inline' => "[B]bold[/B] i [I]italic[/I] te [U]under[/U] i [S]strike[/S]",
    'color_lost' => "[COLOR=red]crveno[/COLOR] [SIZE=4]veliko[/SIZE]",
    'url_attr' => "[URL=https://example.com]klikni[/URL]",
    'url_plain' => "[URL]https://example.com[/URL]",
    'img' => "[IMG]https://example.com/slika.jpg[/IMG]",
    'attach' => "Pogledaj [ATTACH=full]1423[/ATTACH] i [ATTACH]980[/ATTACH]",
    'attach_xf2_type' => "[ATTACH type=\"full\"]92099[/ATTACH]",
    'attach_xf2_alt' => "[ATTACH alt=\"IMG_0413.jpeg\"]62727[/ATTACH]",
    'attach_xf2_multi' => "[ATTACH type=\"full\" width=\"600px\" alt=\"ručka 2 trimer.jpg\"]92112[/ATTACH]",
    'attach_xf2_adjacent' => "[ATTACH type=\"full\" alt=\"a.jpg\"]92112[/ATTACH][ATTACH type=\"full\" alt=\"b.jpg\"]92113[/ATTACH]",
    'url_unfurl' => "[URL unfurl=\"true\"]https://www.index.hr/clanak/2802668.aspx[/URL]",
    'img_xf2' => "[IMG alt=\"x\" width=\"600px\"]https://example.com/s.jpg[/IMG]",
    'bracket_text_space' => "Ovo [nije tag] niti [ovo je tag] ostaje tekst",
    'user' => "Pozdrav [USER=123]Ivan[/USER]!",
    'media' => "[MEDIA=youtube]dQw4w9WgXcQ[/MEDIA]",
    'vb_youtube_hash' => "[youtube:fdced]uTIRsB4CGpw[/youtube:fdced]",
    'vb_quote_hash' => "[quote:ab12]citat iz vBulletina[/quote:ab12]",
    'vb_hash_false_positive' => "[Uredi: kasnije] i [16:9] format ostaju tekst",
    'nested_quote' => "[QUOTE=\"Ana, post: 55, member: 7\"]vanjski [QUOTE=Marko]unutarnji[/QUOTE] kraj[/QUOTE]",
    'list' => "[LIST]\n[*]prvi\n[*]drugi\n[*]treci\n[/LIST]",
    'list_ordered' => "[LIST=1]\n[*]jedan\n[*]dva\n[/LIST]",
    'code' => "[CODE=php]\n\$x = [B]ovo se NE parsira[/B];\n[/CODE]",
    'heading' => "[HEADING=2]Naslov[/HEADING]",
    'table' => "[TABLE]\n[TR][TH]A[/TH][TH]B[/TH][/TR]\n[TR][TD]1[/TD][TD]2[/TD][/TR]\n[/TABLE]",
    'unclosed' => "Tekst s [B]nezatvorenim tagom i [kwh] random zagradom",
    'random_brackets' => "Cijena [1] i [kwh] ostaju tekst, markdown *zvjezdice* escapeane",
    'mismatched' => "[B]bold [I]oba[/B] krivo[/I]",
    'spoiler' => "[SPOILER]tajna[/SPOILER]",
];

$md = new Markdown();
foreach ($cases as $name => $bb) {
    $res = $md->convert($bb);
    echo "### {$name}\n";
    echo "IN : " . str_replace("\n", "\\n", $bb) . "\n";
    echo "OUT: " . str_replace("\n", "\\n", $res['markdown']) . "\n";
    if (!empty($res['audit'])) {
        $tags = array_map(static fn($a) => $a['tag'], $res['audit']);
        echo "AUDIT: " . implode(', ', $tags) . "\n";
    }
    echo "\n";
}
