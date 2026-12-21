(function ($) {
    'use strict';
    const settings = window.OZPBCatalog;
    const table = $('#ozpb-mappings');
    if (!settings || !table.length) return;
    const banner = $('#ozpb-catalog-status');
    function message(xhr) {
        return xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message || '暂时无法读取商品，请检查接口连接后重试。';
    }
    function request(data) {
        return $.ajax({url: settings.url, type: 'POST', dataType: 'json', data: Object.assign({action: 'ozpb_catalog', nonce: settings.nonce}, data)});
    }
    function initialise(row) {
        row.find('.ozpb-product-choice').each(function () {
            const select = $(this);
            const side = select.data('side');
            const status = select.closest('tr').find('.ozpb-row-status');
            select.selectWoo({
                width: '100%', allowClear: true, placeholder: '请选择 ' + side.toUpperCase() + ' 站商品',
                language: {inputTooShort: () => '输入商品名称搜索', searching: () => '正在读取商品…', noResults: () => '没有匹配的商品', errorLoading: () => '加载失败，请查看行内提示', loadingMore: () => '正在加载更多…'},
                ajax: {
                    delay: 250,
                    data: params => ({term: params.term || '', page: params.page || 1}),
                    transport: function (params, success, failure) {
                        const xhr = request({side: side, query: params.data.term || '', page: params.data.page || 1});
                        xhr.done(function (reply) {
                            if (!reply.success) { status.text(reply.data && reply.data.message || '商品读取失败'); failure(); return; }
                            status.text(''); success(reply.data);
                        }).fail(function (response, reason) {
                            if (reason !== 'abort') { status.text(side.toUpperCase() + ' 站：' + message(response)); failure(); }
                        });
                        return xhr;
                    },
                    processResults: data => ({results: data.items, pagination: {more: data.has_more === true}})
                }
            });
        });
    }
    function addRow() {
        const row = $($('#ozpb-mapping-template').html());
        table.append(row); initialise(row); return row;
    }
    initialise(table);
    $('#ozpb-add-mapping').on('click', addRow);
    table.on('click', '.ozpb-remove-mapping', function () {
        const row = $(this).closest('tr');
        row.find('.ozpb-product-choice').selectWoo('destroy'); row.remove();

    });
    const refresh = $('#ozpb-refresh-catalog');
    const form = table.closest('form');
    const saved = new Map();
    table.children('tr').each(function () {
        const a = $(this).find('[data-side="a"] option:selected');
        const b = $(this).find('[data-side="b"] option:selected');
        if (a.val() && b.val()) saved.set(a.val(), {id:b.val(), text:b.text()});
    });
    async function catalog(side) {
        const items = new Map();
        for (let page = 1; page <= 1000; page++) {
            const reply = await request({side, query:'', page});
            if (!reply.success || !Array.isArray(reply.data.items) || typeof reply.data.has_more !== 'boolean') {
                throw new Error(side.toUpperCase() + ' 站商品列表不完整。');
            }
            for (const item of reply.data.items) items.set(item.id, item);
            if (!reply.data.has_more) return Array.from(items.values());
        }
        throw new Error('商品页数超过上限。');
    }
    function selectItem(row, side, item) {
        if (!item) return;
        row.find('[data-side="' + side + '"]').append(new Option(item.text, item.id, true, true)).trigger('change');
    }
    refresh.on('click', async function () {
        if (refresh.prop('disabled')) return;
        refresh.prop('disabled', true);
        banner.text('正在读取两站商品…');
        try {
            const [sources, targets] = await Promise.all([catalog('a'), catalog('b')]);
            const present = new Set(), used = new Set(), blank = [];
            table.children('tr').each(function () {
                const row = $(this), a = row.find('[data-side="a"]').val(), b = row.find('[data-side="b"]').val();
                if (a) present.add(a);
                if (b) used.add(b);
                if (!a && !b) blank.push(row);
            });
            const missing = sources.filter(item => !present.has(item.id));
            if (table.children().length + Math.max(0, missing.length - blank.length) > 200)
                throw new Error('刷新后将超过可保存的 200 行，请先调整绑定数量。');
            for (const item of missing) if (saved.has(item.id)) used.add(saved.get(item.id).id);
            const free = targets.filter(item => !used.has(item.id));
            const byId = new Map(targets.map(item => [item.id, item]));
            const catalogs = {a:new Map(sources.map(item => [item.id, item])), b:byId};
            table.find('.ozpb-product-choice').each(function () {
                const select = $(this), value = select.val(), side = select.data('side');
                if (!value) return;
                const latest = catalogs[side].get(value);
                if (latest) {
                    // SelectWoo caches option text; replace the node so renamed items render immediately.
                    select.find('option:selected').replaceWith(new Option(latest.text, value, true, true));
                    select.trigger('change');
                } else {
                    select.closest('tr').find('.ozpb-row-status').text(side.toUpperCase() + ' 站商品已不可用，保留上次保存的名称。');
                }
            });
            let index = 0;
            for (const item of missing) {
                const row = blank.shift() || addRow(), previous = saved.get(item.id);
                selectItem(row, 'a', item);
                selectItem(row, 'b', previous ? (byId.get(previous.id) || previous) : free[index++]);
            }
            const incomplete = table.children('tr').filter(function () {
                return !$(this).find('[data-side="a"]').val() || !$(this).find('[data-side="b"]').val();
            }).length;
            banner.text('新增 ' + missing.length + ' 行，现有选择已保留。' +
                (incomplete ? '有 ' + incomplete + ' 行未选完整，请补齐或删除。' : '请核对后保存。'));
        } catch (error) {
            banner.text((error.message || message(error)) + ' 已有选择保留。');
        } finally { refresh.prop('disabled', false); }
    });
    form.on('submit', function (event) {
        if (refresh.prop('disabled')) { event.preventDefault(); banner.text('请等待商品刷新完成。'); return; }
        let first;
        table.children('tr').each(function (index) {
            const row = $(this);
            const empty = row.find('.ozpb-product-choice').filter(function () { return !$(this).val(); });
            if (empty.length) {
                row.find('.ozpb-row-status').text('第 ' + (index + 1) + ' 行缺少 ' +
                    empty.map(function () { return $(this).data('side').toUpperCase(); }).get().join('、') + ' 站商品，请选择或删除此行。');
                if (!first) first = empty.first();
            }
        });
        if (!first) {
            const labels = {a:{}, b:{}};
            table.find('.ozpb-product-choice option:selected').each(function () {
                if (this.value && !this.hasAttribute('data-missing-label')) {
                    labels[$(this).parent().data('side')][this.value] = this.text;
                }
            });
            form.find('[name="ozpb_mapping_labels"]').val(JSON.stringify(labels));
        }
        if (first) {
            event.preventDefault();
            banner.text('绑定未保存，请补齐标出的商品。');
            first.selectWoo('open');
        }
    });
})(jQuery);
