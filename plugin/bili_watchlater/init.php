<?php
/**
 * Bili_WatchLater — TT-RSS 插件
 *
 * 在含 B 站视频（BV 号）的动态文章上显示「添加到稍后再看」按钮。
 * 多个视频：每个视频一个按钮，并在按钮后标注视频标题/正文上下文。
 * 点击后由 TT-RSS 后端带着已有的 B 站登录 Cookie 调：
 *   POST https://api.bilibili.com/x/v2/history/toview/add
 *
 * 安全：入口是 TT-RSS 的 pluginhandler，受登录态和 CSRF token 保护；
 * Cookie 只从容器内挂载的只读文件读取，不打日志、不回传给浏览器。
 */

class Bili_WatchLater extends Plugin {

    const COOKIE_FILE = '/run/secrets/bilibili-cookie.env';
    const API_ADD = 'https://api.bilibili.com/x/v2/history/toview/add';
    const MAX_BV_PER_REQUEST = 20;

    /** @var PluginHost */
    private $host;

    public function about() {
        return [
            null,
            'B 站动态文章上一键「稍后再看」：把文章里的 BV 视频加入 B 站稍后再看',
            '大肥鱼',
        ];
    }

    public function api_version() {
        return 2;
    }

    public function flags() {
        return ['needs_curl' => true];
    }

    public function init($host) {
        $this->host = $host;
        $host->add_hook($host::HOOK_ARTICLE_BUTTON, $this);
    }

    public function get_js() {
        return file_get_contents(__DIR__ . '/bili_watchlater.js');
    }

    public function get_css() {
        return file_get_contents(__DIR__ . '/bili_watchlater.css');
    }

    /**
     * 提取文章里的视频及对应标签，按出现顺序去重。
     *
     * 标签优先取正文里紧挨 BV 号前面的文字（例如「第一集丨…」「第一期传送门」「【咖啡】」）；
     * 若 BV 在链接 URL 里（动态主视频的「视频地址：https://…/BV…」），用文章标题；
     * 同一标签撞车时追加 BV 号区分。
     *
     * @param array $line ttrss_entries/ttrss_user_entries 视图的一行
     * @return array<int,array{bvid:string,label:string}>
     */
    public static function extract_videos(array $line) {
        $raw = isset($line['content']) ? (string)$line['content'] : '';

        // 保留 <a href="URL">TEXT</a> 的文字和 href（变成 "TEXT URL"），再按行处理。
        $text = preg_replace_callback(
            '~<a\b[^>]*?\bhref=(["\'])(.*?)\1[^>]*>(.*?)</a>~is',
            function ($m) { return ' ' . $m[3] . ' ' . $m[2] . ' '; },
            $raw
        );
        if ($text === null) $text = $raw;

        $text = preg_replace('~<br\s*/?>~i', "\n", $text);
        $text = preg_replace('~</(?:p|div|li|h[1-6]|blockquote|tr|td)>~i', "\n", $text);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\xc2\xa0", "\r"], [' ', ''], $text);

        $title = isset($line['title']) ? (string)$line['title'] : '';
        $title = html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $title = trim(preg_replace('/\s+/u', ' ', $title));

        $re = '/(?<![0-9A-Za-z])BV[0-9A-Za-z]{10}(?![0-9A-Za-z])/';
        $out = [];
        $seen = [];

        foreach (preg_split('/\n/u', $text) as $ln) {
            if (!preg_match_all($re, $ln, $m, PREG_OFFSET_CAPTURE)) continue;
            foreach ($m[0] as $hit) {
                if (count($out) >= self::MAX_BV_PER_REQUEST) break 2;
                $bv = $hit[0];
                $pos = $hit[1];
                if (isset($seen[$bv])) continue;
                $seen[$bv] = true;
                $out[] = ['bvid' => $bv, 'label' => self::label_for_bv($ln, $pos, $title)];
            }
        }

        // 正文里没有的（例如只在链接/标题里）也补上，标签用文章标题。
        $extra = array_merge([$title], [isset($line['link']) ? (string)$line['link'] : '']);
        foreach ($extra as $s) {
            if (!preg_match_all($re, $s, $m)) continue;
            foreach ($m[0] as $bv) {
                if (isset($seen[$bv]) || count($out) >= self::MAX_BV_PER_REQUEST) continue;
                $seen[$bv] = true;
                $out[] = ['bvid' => $bv, 'label' => $title !== '' ? $title : $bv];
            }
        }

        // 同名标签追加 BV 号，保证多个按钮能区分。
        $counts = [];
        foreach ($out as $v) {
            $k = $v['label'];
            $counts[$k] = isset($counts[$k]) ? $counts[$k] + 1 : 1;
        }
        foreach ($out as &$v) {
            if (isset($counts[$v['label']]) && $counts[$v['label']] > 1) {
                $v['label'] .= ' · ' . $v['bvid'];
            }
        }
        unset($v);

        return $out;
    }

    /** 只返回 BV 号列表（兼容旧调用/测试）。 */
    public static function extract_bvids(array $line) {
        $out = [];
        foreach (self::extract_videos($line) as $v) $out[] = $v['bvid'];
        return $out;
    }

    /**
     * 由 BV 号在正文里的位置算显示的标签。
     */
    private static function label_for_bv($line, $pos, $title) {
        $pre = substr($line, 0, $pos);

        // BV 在 URL 里（"视频地址：https://…/BV…"）：去掉 URL 后看前面有没有文字。
        $pre = trim($pre);
        $pre = preg_replace('~https?://\S+$~u', '', $pre);

        // 去掉本行更早的 BV 号 / URL，避免串到上一个视频。
        $pre = preg_replace('/(?<![0-9A-Za-z])BV[0-9A-Za-z]{10}(?![0-9A-Za-z])/', ' ', $pre);
        $pre = preg_replace('~https?://\S+~u', ' ', $pre);

        // 去掉控制字符，收拢空白。
        $label = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $pre);
        $label = trim(preg_replace('/\s+/u', ' ', $label));
        $label = preg_replace('~^[\s:：、|丨，,。.;；\-–—/]+|[\s:：、|丨，,。.;；\-–—/]+$~u', '', $label);

        // 只剩「视频地址/链接」这类没有信息量的词 → 用文章标题。
        $boiler = ['视频地址', '视频链接', '视频', '地址', '链接', '传送门', '戳这里', '点击这里', '见'];
        if (in_array($label, $boiler, true)) $label = '';

        if ($label === '') $label = $title;
        if ($label === '') return '';
        if (mb_strlen($label) > 70) $label = mb_substr($label, 0, 70) . '…';
        return $label;
    }

    /**
     * 给每篇文章渲染的按钮 HTML（必须是单根节点的合法 XML）。
     * 单视频：一个 watch_later 图标。多视频：每个视频一个「图标 + 标签」的按钮。
     */
    public function hook_article_button($line) {
        $videos = self::extract_videos($line);
        if (!$videos) return '';

        $id = (int)$line['id'];
        $multi = count($videos) > 1;

        $html = "<span class='bili-watchlater-buttons'>";
        foreach ($videos as $v) {
            $bv = $v['bvid'];
            $label = $v['label'];
            $titleAttr = ($multi ? '稍后再看：' : '添加到 B 站稍后再看：') . $label . '（' . $bv . '）';

            $html .= "<span class='bili-watchlater-item'"
                . " data-bili-id='" . $id . "'"
                . " data-bili-bvid='" . htmlspecialchars($bv, ENT_QUOTES, 'UTF-8') . "'"
                . " data-bili-label='" . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . "'"
                . " onclick='Plugins.Bili_WatchLater.addFrom(this)'"
                . " title='" . htmlspecialchars($titleAttr, ENT_QUOTES, 'UTF-8') . "'>"
                . "<i class='material-icons bili-watchlater-icon'>watch_later</i>";

            if ($multi) {
                $html .= "<span class='bili-watchlater-label'>" . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . "</span>";
            }

            $html .= "</span>";
        }
        $html .= "</span>";

        return $html;
    }

    /**
     * pluginhandler 入口（受 TT-RSS 登录态 + csrf_token 保护）。
     * 前端传文章 id 与 bvid；BV 必须确实出现在该文章里，后端重查库校验。
     */
    public function add() {
        header('Content-Type: application/json; charset=utf-8');

        $id = isset($_REQUEST['id']) ? (int)$_REQUEST['id'] : 0;
        $uid = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;

        if ($id <= 0 || $uid <= 0) {
            echo json_encode(['ok' => false, 'message' => '缺少文章编号或登录已失效']);
            return;
        }

        $sth = $this->pdo->prepare(
            "SELECT e.content, e.link, e.title
               FROM ttrss_entries e
               JOIN ttrss_user_entries ue ON ue.ref_id = e.id
              WHERE e.id = ? AND ue.owner_uid = ?
              LIMIT 1"
        );
        $sth->execute([$id, $uid]);
        $line = $sth->fetch(PDO::FETCH_ASSOC);

        if (!$line) {
            echo json_encode(['ok' => false, 'message' => '文章不存在']);
            return;
        }

        $videos = self::extract_videos($line);
        if (!$videos) {
            echo json_encode(['ok' => false, 'message' => '这篇文章里没有找到 BV 号']);
            return;
        }

        $bvid = isset($_REQUEST['bvid']) ? trim((string)$_REQUEST['bvid']) : '';
        if ($bvid === '' && count($videos) === 1) $bvid = $videos[0]['bvid'];
        if (!preg_match('/^BV[0-9A-Za-z]{10}$/', $bvid)) {
            echo json_encode(['ok' => false, 'message' => '缺少或无效的视频 BV 号']);
            return;
        }

        $video = null;
        foreach ($videos as $v) {
            if ($v['bvid'] === $bvid) { $video = $v; break; }
        }
        if ($video === null) {
            echo json_encode(['ok' => false, 'message' => '这个 BV 号不在本文的文章列表里']);
            return;
        }

        $cred = self::read_cookie();
        if ($cred === null) {
            echo json_encode(['ok' => false, 'message' => '读取 B 站 Cookie 失败，请检查挂载和文件权限']);
            return;
        }

        $r = self::add_one($bvid, $cred['cookie'], $cred['csrf']);
        if ($r['ok']) {
            $message = '已加入稍后再看：' . $video['label'];
        } else {
            $message = '加入稍后再看失败：' . self::describe_code($r['code'], $r['message']);
        }

        echo json_encode([
            'ok' => $r['ok'],
            'bvid' => $bvid,
            'label' => $video['label'],
            'code' => $r['code'],
            'message' => $message,
        ], JSON_UNESCAPED_UNICODE);
    }

    /** 读 BILIBILI_COOKIE_0=... 那行，返回 cookie 串与 bili_jct。 */
    private static function read_cookie() {
        $path = getenv('BILI_WATCHLATER_COOKIE_FILE');
        if (!$path) $path = self::COOKIE_FILE;

        $raw = @file_get_contents($path);
        if ($raw === false) return null;

        $cookie = '';
        foreach (preg_split('/\r?\n/', $raw) as $line) {
            if (strpos($line, 'BILIBILI_COOKIE_0=') === 0) {
                $cookie = trim(substr($line, strlen('BILIBILI_COOKIE_0=')));
                break;
            }
        }
        if ($cookie === '') return null;

        $csrf = '';
        foreach (explode(';', $cookie) as $part) {
            $part = trim($part);
            if (strpos($part, 'bili_jct=') === 0) {
                $csrf = substr($part, strlen('bili_jct='));
                break;
            }
        }
        if ($csrf === '') return null;

        return ['cookie' => $cookie, 'csrf' => $csrf];
    }

    /** 单次 POST toview/add。返回 ['ok'=>bool, 'code'=>int|null, 'message'=>string]。 */
    private static function add_one($bvid, $cookie, $csrf) {
        $ch = curl_init(self::API_ADD);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query(['bvid' => $bvid, 'csrf' => $csrf]),
            CURLOPT_HTTPHEADER => [
                'Cookie: ' . $cookie,
                'Referer: https://www.bilibili.com/',
                'Origin: https://www.bilibili.com',
                'User-Agent: Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_ENCODING => '',
            CURLOPT_FOLLOWLOCATION => false,
        ]);

        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false || $errno) {
            return ['ok' => false, 'code' => null, 'message' => '接口请求失败：' . $err];
        }

        $j = json_decode($body, true);
        if (!is_array($j) || !array_key_exists('code', $j)) {
            return ['ok' => false, 'code' => null,
                'message' => '返回无法解析（HTTP ' . $http . '）'];
        }

        return ['ok' => (int)$j['code'] === 0,
            'code' => (int)$j['code'],
            'message' => isset($j['message']) ? (string)$j['message'] : ''];
    }

    private static function describe_code($code, $raw = '') {
        switch ($code) {
            case -101: return 'B 站登录态已失效，请更新 Cookie';
            case -111: return 'B 站 CSRF 校验失败，请更新 Cookie';
            case 90001: return 'B 站稍后再看列表已满';
            case 90003: return '视频不存在或已被删除';
            case -400: return 'B 站返回请求错误（-400）';
            case null: return 'B 站接口无法访问：' . $raw;
            default: return 'B 站返回 code=' . $code . ($raw !== '' ? '：' . $raw : '');
        }
    }
}