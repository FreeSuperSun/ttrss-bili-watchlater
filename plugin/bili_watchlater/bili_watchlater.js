/* global Plugins, xhr, App, Notify */

Plugins.Bili_WatchLater = {
    addFrom: function (el) {
        if (!el || el.getAttribute('data-bili-busy') === '1') return;

        var id = el.getAttribute('data-bili-id');
        var bvid = el.getAttribute('data-bili-bvid');
        if (!id || !bvid) return;

        el.setAttribute('data-bili-busy', '1');
        el.classList.add('bili-watchlater-busy');

        Notify.progress('正在加入稍后再看...', true);

        xhr.json('backend.php', App.getPhArgs('bili_watchlater', 'add', {id: id, bvid: bvid}), function (reply) {
            Notify.close();
            el.removeAttribute('data-bili-busy');
            el.classList.remove('bili-watchlater-busy');

            if (reply && reply.ok) {
                Notify.info(reply.message || '已加入 B 站稍后再看');
                var icon = el.querySelector('.bili-watchlater-icon');
                if (icon) icon.textContent = 'check_circle';
                el.classList.add('bili-watchlater-done');
                el.setAttribute('title', reply.message || '已加入 B 站稍后再看');
            } else {
                Notify.error((reply && reply.message) || '加入稍后再看失败');
            }
        }, function () {
            Notify.close();
            el.removeAttribute('data-bili-busy');
            el.classList.remove('bili-watchlater-busy');
            Notify.error('加入稍后再看失败：请求超时或网络错误');
        });
    }
};
