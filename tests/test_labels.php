<?php
/** 多视频按钮标签测试（PHP 8.0）。php tests/test_labels.php */
class Plugin {}
require __DIR__ . '/../plugin/bili_watchlater/init.php';

$pass = 0; $fail = 0;
function check($name, $cond, $extra = '') {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS $name\n"; }
    else { $fail++; echo "FAIL $name $extra\n"; }
}

$multi = json_decode(file_get_contents(__DIR__ . '/fixtures_multi.json'), true);
$bad = 0; $total = 0; $dupBad = 0;
foreach ($multi as $a) {
    $v = Bili_WatchLater::extract_videos($a);
    $total += count($v);
    if (count($v) !== count($a['bvs'])) { $bad++; echo "COUNT MISMATCH id={$a['id']} got ".count($v)." want ".count($a['bvs'])."\n"; }
    $labels = array_column($v, 'label');
    foreach ($labels as $l) if (trim($l) === '') $bad++;
    if (count($labels) !== count(array_unique($labels))) $dupBad++;
}
check('25 multi fixtures: counts + nonempty labels', $bad === 0, "bad=$bad");
check('labels unique within each multi article', $dupBad === 0, "dupBad=$dupBad");
echo "multi articles: ".count($multi).", videos: $total\n";

$byId = [];
foreach ($multi as $a) $byId[$a['id']] = Bili_WatchLater::extract_videos($a);

$labels = array_column($byId[128663], 'label');
check('episode label 1', strpos($labels[0], '第一集丨敬汉卿破产') === 0, $labels[0]);
check('episode label 7', strpos($labels[6], '第七集丨我捐助了一个村的贫困老人') === 0, $labels[6]);

$labels = array_column($byId[597414], 'label');
check('传送门 labels', in_array('第一期传送门', $labels, true) && in_array('第二期传送门', $labels, true), implode(' | ', $labels));

$labels = array_column($byId[619248], 'label');
check('bracket labels', in_array('【咖啡】', $labels, true) && in_array('【千杯不醉3】', $labels, true), implode(' | ', array_slice($labels, 0, 6)));

$labels = array_column($byId[307860], 'label');
$c = 0; foreach ($labels as $l) if (strpos($l, '二次元求生之路') === 0) $c++;
check('duplicate labels got BV suffix to stay unique', $c === 2 && count(array_unique($labels)) === count($labels), implode(' | ', array_slice($labels, 0, 4)));

$labels = array_column($byId[555695], 'label');
check('b23 BV label not a long paragraph', mb_strlen($labels[0]) < 40, $labels[0]);

// hook_article_button returns valid single-root XML + one item per video
$line = $multi[0];
$line['id'] = 999001;
$plugin = new Bili_WatchLater();
$html = $plugin->hook_article_button($line);
$dom = new DOMDocument();
$ok = @$dom->loadXML($html);
check('hook HTML is valid XML', $ok === true, $html ? substr($html, 0, 200) : 'empty');
check('hook HTML has one item per video', $ok && substr_count($html, "class='bili-watchlater-item'") === count($line['bvs']));
check('hook HTML labels present', $ok && substr_count($html, "class='bili-watchlater-label'") === count($line['bvs']));

// single: no visible label, one item
$single = json_decode(file_get_contents(__DIR__ . '/fixtures.json'), true)[0];
$single['id'] = 999002;
$h2 = $plugin->hook_article_button($single);
$ok = @$dom->loadXML($h2);
check('single video: valid XML, no label span', $ok && substr_count($h2, "bili-watchlater-item") === 1 && substr_count($h2, "bili-watchlater-label") === 0);
check('single video: has data-bili-bvid', strpos($h2, "data-bili-bvid='BV171UYzhEvC'") !== false);

// no bv -> no button
$h3 = $plugin->hook_article_button(['id' => 1, 'content' => '<p>纯文字</p>', 'title' => 'x', 'link' => 'x']);
check('no BV -> empty', $h3 === '');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
