<?php
/** 用 PHP 8.0 跑：php tests/test_extract.php */
class Plugin {}

require __DIR__ . '/../plugin/bili_watchlater/init.php';

$pass = 0; $fail = 0;
function check($name, $cond) {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS $name\n"; }
    else { $fail++; echo "FAIL $name\n"; }
}

$fixtures = json_decode(file_get_contents(__DIR__ . '/fixtures.json'), true);
$expected = [
    663220 => ['BV171UYzhEvC'],
    663031 => [],
    662978 => [],
    663019 => ['BV17pUaztEec'],
    662852 => ['BV1eSmmzcEie'],
    662715 => [],
];
foreach ($fixtures as $a) {
    $got = Bili_WatchLater::extract_bvids($a);
    check('fixture ' . $a['id'], $got === $expected[$a['id']]);
}

$multi = ['content' => '<a href="https://www.bilibili.com/video/BV1PSm2zGE7G">a</a>'
    . '<a href="https://www.bilibili.com/video/BV1X6UizhE2r">b</a>'
    . ' again https://www.bilibili.com/video/BV1PSm2zGE7G'];
check('multi order + dedupe', Bili_WatchLater::extract_bvids($multi) === ['BV1PSm2zGE7G', 'BV1X6UizhE2r']);

check('no bv', Bili_WatchLater::extract_bvids(['content' => '<p>纯文字动态，没有视频</p>']) === []);
check('boundary prefix', Bili_WatchLater::extract_bvids(['content' => 'ABV1PSm2zGE7G']) === []);
check('too short', Bili_WatchLater::extract_bvids(['content' => 'BV1PSm2zGE7']) === []);
check('entity decoded', Bili_WatchLater::extract_bvids(['content' => '&#66;V1PSm2zGE7G']) === ['BV1PSm2zGE7G']);
check('from link only', Bili_WatchLater::extract_bvids(['link' => 'https://www.bilibili.com/video/BV1PSm2zGE7G']) === ['BV1PSm2zGE7G']);
check('av not handled', Bili_WatchLater::extract_bvids(['content' => 'https://www.bilibili.com/video/av41687433']) === []);

$tmp = tempnam(sys_get_temp_dir(), 'bili');
file_put_contents($tmp, "BILIBILI_COOKIE_0=SESSDATA=x%2Cy; bili_jct=abc123; DedeUserID=1\n");
putenv('BILI_WATCHLATER_COOKIE_FILE=' . $tmp);
$m = new ReflectionMethod('Bili_WatchLater', 'read_cookie');
$m->setAccessible(true);
$cred = $m->invoke(null);
check('cookie parse', $cred === ['cookie' => 'SESSDATA=x%2Cy; bili_jct=abc123; DedeUserID=1', 'csrf' => 'abc123']);

putenv('BILI_WATCHLATER_COOKIE_FILE=/nonexistent/bili-cookie.env');
check('missing cookie file -> null', $m->invoke(null) === null);
unlink($tmp);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);