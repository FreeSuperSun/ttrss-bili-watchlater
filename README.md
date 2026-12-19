# ttrss-bili-watchlater

在 [Tiny Tiny RSS](https://tt-rss.org/)（TT-RSS）的 **B 站动态文章** 上加一个「稍后再看」按钮：点一下，就把这条动态里的视频加入你的 B 站账号「稍后再看」。

适用于用 TT-RSS 订阅了 [RSSHub](https://github.com/DIYgod/RSSHub) 生成的 B 站用户动态源（`/bilibili/user/dynamic/:uid`）的用户。

- 单视频 → 文章右下角多一个 `watch_later` 图标，点击即加入；
- 多视频 → **每个视频一个按钮**，图标后面标注是哪个视频（正文上下文，如「第一期传送门」「第一集丨…」「【咖啡】」；主视频用文章标题）；
- 没有视频的纯文字动态不显示按钮。

> 这是非官方的个人项目：调用的是 B 站网页端「添加稍后再看」接口（`x/v2/history/toview/add`，非正式开放 API），接口/字段以后可能变。

## 特性

- **多视频分按钮**：一篇动态里有多个 BV 时不再只能加第一个；每个视频独立按钮、独立状态（成功后各自变 `check_circle`）。
- **服务端操作**：由 TT-RSS 后端带 B 站登录 Cookie 调接口；Cookie 不进浏览器、不写日志。
- **安全校验**：走 TT-RSS 登录会话 + `csrf_token`；后端按文章 id + 当前用户重新查文章、重新提取 BV，只接受确实出现在该文章里的 BV 号。
- **零 Composer 依赖**：一个 PHP 文件 + 一个 JS + 一个 CSS。
- 中文错误提示：-101（Cookie 失效）、-111（CSRF 错）、90001（列表满）、90003（稿件被删）等都有文案。
- 有单测：覆盖 6 篇单视频 + 25 篇多视频真实动态（111 个视频）以及解析边界。

## 依赖

| 依赖 | 必需 | 说明 |
|---|---|---|
| **Tiny Tiny RSS** | 是 | 需要插件 API v2 的 `HOOK_ARTICLE_BUTTON` 与 `pluginhandler`。实测于 `wangqiru/ttrss:latest` 镜像（代码 commit `ed2cbef`，2022-08-01）+ PHP 8.0.22；其他版本未逐一测试。 |
| **PHP** | 是 | 8.0+（实测 8.0.22）。需要 `curl` 扩展（HTTPS 请求）、`mbstring`（`mb_strlen`）、`json`；PDO 由 TT-RSS 自带。 |
| **RSSHub** | 是 | 负责把 B 站用户动态变成 RSS，例如 `https://<你的RSSHub>/bilibili/user/dynamic/<UID>`。B 站接口要登录态，RSSHub 也需要配 B 站 Cookie（通常环境变量 `BILIBILI_COOKIE_0`），否则可能 412/503。 |
| **B 站账号 Cookie** | 是 | 必须含 `SESSDATA` 和 `bili_jct`。Cookie 等同于登录凭据，请当密码保管。 |
| **网络** | 是 | TT-RSS 所在机器能 HTTPS 访问 `https://api.bilibili.com`；TT-RSS 能访问 RSSHub。 |
| 反向代理 + HTTPS | 建议 | 如 nginx/Caddy。建议给 TT-RSS 配 HTTPS，保护登录态和页面内容。 |
| Cookie 续期 | 建议 | `SESSDATA` 会过期，本插件不负责刷新；需要你自己或脚本更新 Cookie 文件。 |

不需要浏览器扩展；不需要额外数据库；不需要单独 daemon。

## 快速开始

### 1. RSSHub 侧：准备 B 站动态源

RSSHub 的 B 站用户动态路由（官方文档：<https://docs.rsshub.app/routes/bilibili>）：

    https://<rsshub-host>/bilibili/user/dynamic/<UID>

- 在 RSSHub 里配置 B 站 Cookie（RSSHub 用环境变量 `BILIBILI_COOKIE_0`，值与下面同格式）。B 站接口对未登录请求会限流/412。
- 在 TT-RSS → 订阅源 → 添加上面这个地址，分类按喜好。
- 打开一篇视频动态，正文应能看到 `https://www.bilibili.com/video/BV…` 的链接——插件靠它识别。

### 2. 准备 Cookie 文件

从**已登录**的 bilibili.com 浏览器里导出 Cookie（开发者工具 → Application/Storage → Cookies → `.bilibili.com`，或任意请求的 Request Headers 里的 `Cookie`）。把多条 Cookie 用 `; ` 拼成一行：

    BILIBILI_COOKIE_0=SESSDATA=...; bili_jct=...; DedeUserID=...; buvid3=...; ...

- 整个文件只有这一行（可带其他行，插件只读以 `BILIBILI_COOKIE_0=` 开头的那行）。
- 至少必须有 `SESSDATA` 和 `bili_jct`；建议把浏览器里的 Cookie 全带上。
- 插件默认读 `/run/secrets/bilibili-cookie.env`。也可以用环境变量 `BILI_WATCHLATER_COOKIE_FILE` 指定别的路径（要保证 PHP-FPM 进程能看到该变量，否则直接改 `init.php` 里的 `COOKIE_FILE` 常量）。
- 权限：只给 PHP-FPM 运行用户读。放到 webroot **之外**。例：

      install -o <php-fpm-user> -g <php-fpm-group> -m 400 bilibili-cookie.env /run/secrets/bilibili-cookie.env

> 同一个 Cookie 文件也可以给 RSSHub 使用（两者共用登录态）。

### 3. 安装插件并启用

把 `plugin/bili_watchlater/` 整个目录复制到 TT-RSS 的 `plugins.local/` 下（容器里是 `/var/www/plugins.local/bili_watchlater`）：

    git clone https://github.com/FreeSuperSun/ttrss-bili-watchlater.git
    cp -a ttrss-bili-watchlater/plugin/bili_watchlater /path/to/tt-rss/plugins.local/

然后在 TT-RSS 的环境变量里把它加入 `ENABLE_PLUGINS`（原有项要保留）：

    ENABLE_PLUGINS=auth_internal,fever,bili_watchlater

Docker Compose 的关键部分（示意）：

    services:
      ttrss:
        image: wangqiru/ttrss:latest
        environment:
          - ENABLE_PLUGINS=auth_internal,fever,bili_watchlater
        volumes:
          - ./plugins.local:/var/www/plugins.local   # 让插件在容器重建后还在
          - /path/to/bilibili-cookie.env:/run/secrets/bilibili-cookie.env:ro

重建/重启容器，登录 TT-RSS，**强刷**（Ctrl/Cmd+Shift+R）一篇 B 站动态页面即可看到 `watch_later` 图标。

## 配置项

| 配置 | 默认 | 说明 |
|---|---|---|
| `COOKIE_FILE`（PHP 常量） | `/run/secrets/bilibili-cookie.env` | 含 `BILIBILI_COOKIE_0=…` 一行的文件 |
| `BILI_WATCHLATER_COOKIE_FILE`（env） | 未设 | 覆盖 `COOKIE_FILE`；PHP-FPM 默认 `clear_env` 时可能读不到，注意检查 |
| `MAX_BV_PER_REQUEST` | 20 | 一篇文章最多处理多少个 BV（按出现顺序） |
| 插件启用 | — | `ENABLE_PLUGINS` 里加 `bili_watchlater` |

没有后台设置页面；没有数据库表。

## 工作方式

```mermaid
sequenceDiagram
    participant U as 浏览器
    participant T as TT-RSS (PHP)
    participant B as api.bilibili.com

    U->>T: 打开 B 站动态订阅
    T->>T: HOOK_ARTICLE_BUTTON → 从正文提取 BV + 标签
    T-->>U: 渲染 watch_later 按钮（每个视频一个）
    U->>T: 点击 → backend.php op=pluginhandler, add, id, bvid, csrf_token
    T->>T: 登录检查 + CSRF 检查 + 按 uid 重查文章 + 确认 bvid 在本文
    T->>B: POST x/v2/history/toview/add (bvid, csrf; Cookie: SESSDATA…)
    B-->>T: {code:0} 或错误码
    T-->>U: JSON 回执 → Notify 提示，图标变 check_circle
```

1. **`hook_article_button($line)`**：TT-RSS 渲染文章时被调用；`$line` 里有 `id`、`content`、`link`、`title`。
2. **`extract_videos()`**：HTML 去标签 / 解实体 / 按 `<br>` 等换行后，用
   `(?<![0-9A-Za-z])BV[0-9A-Za-z]{10}(?![0-9A-Za-z])` 提取、按出现顺序去重。
3. **按钮**：`<span class="bili-watchlater-buttons">` 内每个视频一个 `.bili-watchlater-item`，带 `data-bili-id` / `data-bili-bvid` / `data-bili-label`；单视频时不显示标签文字，多视频时显示。
4. **点击**：`xhr.json('backend.php', {op:'pluginhandler', plugin:'bili_watchlater', method:'add', id, bvid, csrf_token})`。`xhr` 会自动附上 TT-RSS 的 `__csrf_token`。
5. **后端**：`pluginhandler` → `PluginHandler::catchall` 校验登录与 CSRF → `Bili_WatchLater::add()` 重查文章 → 再调 `extract_videos()` → 要求 submit 的 `bvid` 出现在该文章列表里 → 读 Cookie → 调 B 站。
6. **B 站**：`POST https://api.bilibili.com/x/v2/history/toview/add`，form 参数 `bvid` + `csrf`（`csrf` 取 Cookie 里的 `bili_jct`），Cookie 里带 `SESSDATA`。返回 `code:0` 成功。

接口参考：<https://github.com/SocialSisterYi/bilibili-API-collect/blob/e99f64c9b5c2bbd156e95ca254620378a22697f7/docs/historytoview/toview.md>（社区整理，非官方）。

## 多视频标签怎么来的

- 取**同一行里、紧挨 BV 号前面**的正文（HTML 解实体后）。典型能拿到：
  `第一期传送门`、`第二期传送门`、`第一集丨敬汉卿破产，逆袭当上“传销大佬”`、`【咖啡】`、`彻底打假：“韩国申遗溯源”谣言溯源…`。
- 若 BV 出现在链接 URL 里（主视频的 `视频地址：https://…/BV…`）：去掉 URL 后看前缀，前缀为空/只有「视频地址」这类词 → **用文章标题**。
- 同一篇里标签撞车 → 自动追加 ` · BV号`。
- 标签是**正文上下文**，不是 B 站 API 的官方完整视频标题（例如会只显示「申遗究竟申的是啥？」，而官方标题更长）。需要官方标题可另接 `x/web-interface/view?bvid=…`。
- 最多取 20 个 BV；超出的不显示。

## 边界与已知限制

- **只识别 BV 号**（12 位，`BV` 开头），按正文/链接/标题里的链接文字和 href 找。
- 不处理 `b23.tv` / `bili2233.cn` 短链（正文里直接写了 `b23.tv/BV…` 的还能认出 BV 号；纯短码不行）与 `av` 号 → 这类动态不显示按钮。
- 不处理纯文字动态（本来也没有视频可加）；直播、番剧、动态图片等不在范围内。
- 点按钮只做「添加到稍后再看」，**不删除、不清空**；要去掉请去 B 站稍后再看页操作。
- 重复添加同一个视频会返回什么，没有单独实测；若 B 站回 -400/90001/90003，页面会显示中文报错。
- 用的是 B 站 web 接口，**非正式 API**，可能变；账号风控、列表容量等由 B 站决定。
- 不自动给文章已读/星标，不改变 TT-RSS 原有行为。

## 常见错误与排查

| 现象 | 原因 / 处理 |
|---|---|
| 文章上没有 `watch_later` | 该文章没有 BV 号（纯文字动态）；插件没启用；JS/CSS 缓存未刷新（强刷）；其它插件把按钮挤掉。 |
| 「读取 B 站 Cookie 失败，请检查挂载和文件权限」 | TT-RSS 的 PHP-FPM 用户读不到 Cookie：检查路径，以及像 `nobody` 这样的运行用户对 `400` 文件是否有读权限（应让文件的 owner 是 PHP-FPM 用户，或 group 可读）；挂载是否真的挂进容器（`docker inspect` 看 Mounts）。 |
| 提示 -101「B 站登录态已失效」 | `SESSDATA` 过期或已退出。重新导出 Cookie 写入文件。 |
| 提示 -111「B 站 CSRF 校验失败」 | `bili_jct` 与 `SESSDATA` 不配套/已过期。重新导出同一批 Cookie。 |
| 提示 90001「稍后再看列表已满」 | 去 B 站稍后再看删一些。 |
| 提示 90003「视频不存在或已被删除」 | 稿件没了。 |
| 提示 -400「请求错误」 | BV 或参数异常；通常是旧页面数据。 |
| 返回 `E_UNAUTHORIZED` | TT-RSS 登录过期 / CSRF token 缺失（刷新页面重新登录）。 |
| 自己用 curl 调 add 被拒 | 那是预期行为；接口同时校验 TT-RSS 登录 + CSRF + bvid 是否在该文章里。 |
| 想确认插件有没有被加载 | 打开 TT-RSS 页面看 `bili_watchlater` 的 JS/CSS 是否在 HTML 里；容器里 `docker exec ttrss php -l /var/www/plugins.local/bili_watchlater/init.php`。 |

### Cookie 的刷新

- 建议像 RSSHub 那样定期更新 `BILIBILI_COOKIE_0`（本仓库不包含刷新脚本）。
- 如果通过绑定挂载**单个文件**，而更新方式又是 `rename`（原子替换），容器里可能继续看到旧 inode 内容。解决办法：挂**目录**，或更新时原地覆盖（`cat new > old`）。
- 一处典型做法是每分钟把主 Cookie 文件拷贝到 TT-RSS 专用户可读的副本：

      * * * * * root /bin/cat /path/to/bilibili-cookie.env > /path/to/ttrss-bili-cookie.env

  副本 owner 设为 PHP-FPM 用户、mode 400，TT-RSS 只读挂在 `/run/secrets/bilibili-cookie.env`。

## 安全说明

- Cookie 是账号级登录凭据；不要提交、不要贴到 issue、不要放进 webroot。
- 插件只在服务端读 Cookie，经 HTTPS 调 B 站；不会把 Cookie 或 `csrf` 返回给浏览器；不写日志。
- 所有写请求都走 TT-RSS 登录态 + `csrf_token`，并校验文章归属（owner_uid）与 BV 属于该文章——外部不能靠一个 GET 链接随便给账号加视频。
- 建议给 TT-RSS 开 HTTPS（否则登录 Cookie 和页面都可能被监听）。
- 请只用于自己的账号，遵守 B 站服务条款；接口限流/风控的风险自负。

## 开发与测试

仓库结构：

    plugin/bili_watchlater/init.php          # TT-RSS 插件主体（按钮、提取、add 后端、Cookie、API 调用）
    plugin/bili_watchlater/bili_watchlater.js
    plugin/bili_watchlater/bili_watchlater.css
    tests/test_extract.php                   # 15 项（单视频 fixture、解析、边界、Cookie 解析）
    tests/test_labels.php                    # 14 项（25 篇多视频真实动态、标签唯一、按钮 XML）
    tests/fixtures.json                      # 真实动态正文 fixture（6 篇）
    tests/fixtures_multi.json                # 多视频 fixture（25 篇 / 111 个视频）

跑测试（不需要 TT-RSS，PHP 8.0+ 即可；脚本里 stub 了 `Plugin` 类）：

    php -l plugin/bili_watchlater/init.php
    php tests/test_extract.php
    php tests/test_labels.php
    node --check plugin/bili_watchlater/bili_watchlater.js

测试用的 Cookie 是假的（`SESSDATA=x%2Cy; bili_jct=abc123`），不是真凭据。

## 常见问题（FAQ）

**Q：为什么不用一个「添加到稍后再看」链接直接跳 B 站？**
A：B 站的添加接口是 POST + CSRF（`bili_jct`），而且需要登录态；普通 URL 无法一步完成。社区早年流传的 `watchlater/#/BV…` 老招依赖旧前端，现在的稍后再看页已不是那套路由，故用官方网页接口。

**Q：能改成加到收藏夹吗？**
A：不行——现在只对接了稍后再看。收藏夹是另一套接口（`x/v3/fav/resource/deal` 等），需另写。

**Q：可以给单个视频加自己的标题吗？**
A：目前标签取自正文；想改成 B 站官方标题，可以在 `extract_videos` 里对 BV 查 `x/web-interface/view` 并加缓存。

**Q：标签太长 / 布局挤？**
A：改 `bili_watchlater.css` 里 `.bili-watchlater-label` 的 `max-width`；hover 的 `title` 里有完整标签和 BV 号。

**Q：支持新的 TT-RSS 版本吗？**
A：只实际验证了上面写的 2022-08 版镜像（PHP 8.0.22）。新版本若还保留 `HOOK_ARTICLE_BUTTON` / API v2，理论可用；没有测。

## 许可证 / 致谢

- 本项目未附带专门开源许可证；请按 GitHub 页面显示的许可状态使用。
- 感谢 [Tiny Tiny RSS](https://tt-rss.org/)、[RSSHub](https://github.com/DIYgod/RSSHub) 与 [bilibili-API-collect](https://github.com/SocialSisterYi/bilibili-API-collect)。
- 与 Bilibili、TT-RSS 官方均无关联，使用自担风险。

---

GitHub：<https://github.com/FreeSuperSun/ttrss-bili-watchlater>
