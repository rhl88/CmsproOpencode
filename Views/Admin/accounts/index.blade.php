<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>OpenCode 账号管理</title>
    <link rel="stylesheet" href="{{ asset('CmsProUi/component/pear/css/pear.css') }}">
    <link rel="stylesheet" href="{{ asset('CmsProUi/font-awesome/4.7.0/css/font-awesome.min.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/admin.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/variables.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/reset.css') }}">
    <style>
        .pear-container { padding: 15px; }
        .page-title { font-size: 18px; font-weight: 600; margin-bottom: 15px; color: #333; }
        .page-title i { margin-right: 8px; color: #1e9fff; }
    </style>
</head>
<body>
<div class="pear-container">
    <div class="page-title"><i class="fa fa-user-circle"></i> OpenCode 账号管理</div>
    {{-- 搜索条件卡 --}}
    <div class="layui-card">
        <div class="layui-card-body">
            <form class="layui-form" lay-filter="accountFilter">
                <div class="layui-form-item layui-inline-group">
                    <div class="layui-inline">
                        <label class="layui-form-label">关键词</label>
                        <div class="layui-input-inline" style="width:220px;">
                            <input type="text" name="keyword" id="keyword" placeholder="账号名称" autocomplete="off" class="layui-input">
                        </div>
                    </div>
                    <div class="layui-inline">
                        <button class="layui-btn layui-btn-sm" lay-submit lay-filter="btnSearch"><i class="fa fa-search"></i> 搜索</button>
                        <button type="reset" class="layui-btn layui-btn-sm layui-btn-primary" id="btnReset"><i class="fa fa-refresh"></i> 重置</button>
                        <button type="button" class="layui-btn layui-btn-sm layui-btn-normal" id="btnAdd"><i class="fa fa-plus"></i> 新增账号</button>
                        <button type="button" class="layui-btn layui-btn-sm layui-btn-warm" id="btnTestAll"><i class="fa fa-stethoscope"></i> 测试全部</button>
                    </div>
                </div>
            </form>
            <table id="accountTable" lay-filter="accountTable"></table>
        </div>
    </div>
</div>

{{-- 状态列模板 --}}
<script type="text/html" id="statusTpl">
@verbatim
    {{# if(d.status === 1){ }}
    <span class="layui-badge layui-bg-green">启用</span>
    {{# } else if(d.status === 2){ }}
    <span class="layui-badge layui-bg-orange">额度耗尽</span>
    {{# } else if(d.status === 3){ }}
    <span class="layui-badge layui-bg-red">认证失败</span>
    {{# } else { }}
    <span class="layui-badge layui-bg-gray">禁用</span>
    {{# } }}
@endverbatim
</script>

{{-- 优先级列模板 --}}
<script type="text/html" id="priorityTpl">
@verbatim
    {{# if(d.priority === 1){ }}
    <span class="layui-badge layui-bg-red">优先</span>
    {{# } else { }}
    <span class="layui-badge layui-bg-gray">普通</span>
    {{# } }}
@endverbatim
</script>

{{-- 耗尽模型列模板 --}}
{{-- 显示耗尽模型数量，点击查看详情（鼠标悬停样式提示可点击） --}}
<script type="text/html" id="quotaTpl">
@verbatim
    {{# if(d.quotas && d.quotas.length > 0){ }}
    <a lay-event="viewQuota" style="cursor:pointer;color:#FF5722;" title="点击查看耗尽模型详情">
        {{ d.quotas.length }} 个
    </a>
    {{# } else { }}
    <span style="color:#999;">-</span>
    {{# } }}
@endverbatim
</script>

{{-- 操作列模板 --}}
<script type="text/html" id="actionTpl">
@verbatim
    <a class="layui-btn layui-btn-xs" lay-event="edit">编辑</a>
    {{# if(d.status === 3){ }}
    <a class="layui-btn layui-btn-xs layui-btn-danger" lay-event="reauth">重新配置</a>
    {{# } }}
    {{# if(d.priority === 1){ }}
    <a class="layui-btn layui-btn-xs layui-btn-warm" lay-event="unpriority">取消</a>
    {{# } else { }}
    <a class="layui-btn layui-btn-xs" lay-event="priority">优先</a>
    {{# } }}
    <a class="layui-btn layui-btn-xs layui-btn-normal" lay-event="test">测试</a>
    <a class="layui-btn layui-btn-xs layui-btn-danger" lay-event="del">删除</a>
@endverbatim
</script>

<script src="{{ asset('CmsProUi/component/layui/layui.js') }}"></script>
<script src="{{ asset('CmsProUi/component/pear/pear.js') }}"></script>
<script>
layui.use(['table', 'form', 'layer', 'jquery'], function () {
    var table = layui.table,
        form = layui.form,
        layer = layui.layer,
        $ = layui.jquery;

    // CSRF Token + 401 处理
    $.ajaxSetup({
        headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
        statusCode: {
            401: function () {
                layer.msg('登录已过期，请重新登录', { icon: 2, time: 1500 }, function () {
                    window.location.href = '/admin/login?redirect=' + encodeURIComponent(window.location.pathname + window.location.search);
                });
            }
        }
    });

    var cols = [[
        { title: 'ID', field: 'id', align: 'center', width: 70, sort: true },
        { title: '账号名称', field: 'name', minWidth: 160 },
        { title: 'API Key', field: 'api_key_preview', align: 'center', width: 180, templet: function (d) {
            if (!d.api_key_preview) return '<span style="color:#999;">-</span>';
            // 仅展示脱敏预览，不暴露完整凭证
            return '<span style="font-family:monospace;font-size:12px;color:#1e9fff;">' + d.api_key_preview + '</span>';
        } },
        { title: '状态', field: 'status', align: 'center', width: 100, templet: '#statusTpl' },
        { title: '优先级', field: 'priority', align: 'center', width: 90, templet: '#priorityTpl' },
        { title: '调用次数', field: 'call_count', align: 'center', width: 100, sort: true },
        { title: '最后使用时间', field: 'last_used_at', align: 'center', width: 170, templet: function (d) { return d.last_used_at || '-'; } },
        { title: '占用代理', field: 'bound_proxy', align: 'center', width: 150, templet: function (d) {
            if (!d.bound_proxy) return '<span style="color:#999;">-</span>';
            if (d.bound_proxy === '直连本地') return '<span class="layui-badge layui-bg-cyan">直连本地</span>';
            // 占用代理仅展示 host，不显示端口号
            return '<span style="font-family:monospace;font-size:12px;color:#1e9fff;">' + d.bound_proxy.split(':')[0] + '</span>';
        } },
        { title: '耗尽模型', field: 'quotas', align: 'center', width: 130, templet: '#quotaTpl' },
        { title: '创建时间', field: 'create_time', align: 'center', width: 170 },
        { title: '操作', toolbar: '#actionTpl', align: 'center', width: 340, fixed: 'right' }
    ]];

    table.render({
        elem: '#accountTable',
        url: '/admin/cmspro/opencode/accounts/list',
        request: { pageName: 'page', limitName: 'per_page' },
        response: { statusCode: 0 },
        page: {
            layout: ['count', 'prev', 'page', 'next', 'limit'],
            groups: 5,
            limit: 15,
            limits: [15, 30, 50, 100]
        },
        cols: cols,
        skin: false,
        parseData: function (res) {
            return {
                code: 0,
                msg: '',
                count: res.pagination ? res.pagination.total : 0,
                data: res.items || []
            };
        }
    });

    // 搜索
    form.on('submit(btnSearch)', function (data) {
        table.reload('accountTable', { where: data.field, page: { curr: 1 } });
        return false;
    });

    // 重置
    $('#btnReset').on('click', function () {
        $('#keyword').val('');
        table.reload('accountTable', { where: { keyword: '' }, page: { curr: 1 } });
    });

    // 新增账号
    $('#btnAdd').on('click', function () {
        layer.open({
            type: 2,
            title: '新增账号',
            area: ['550px', '500px'],
            shade: [0.5, '#000'],
            shadeClose: 0,
            closeBtn: 1,
            content: '/admin/cmspro/opencode/accounts/create',
            end: function () {
                reloadTable();
            }
        });
    });

    // 测试全部：轮询测试所有账号，完成后刷新列表
    $('#btnTestAll').on('click', function () {
        var loadIdx = layer.load(1, { shade: [0.3, '#000'] });
        $.ajax({
            url: '/admin/cmspro/opencode/accounts/test-all',
            type: 'POST',
            dataType: 'json',
            success: function (res) {
                layer.close(loadIdx);
                if (res.success) {
                    // 展示每个账号的测试结果
                    var rows = res.data || [];
                    var html = '<div style="padding:15px 20px;max-height:400px;overflow-y:auto;">';
                    html += '<div style="margin-bottom:10px;color:#666;font-size:13px;">' + (res.message || '') + '</div>';
                    html += '<table class="layui-table" style="margin:0;">';
                    html += '<thead><tr><th style="width:40px;text-align:center;">#</th><th>账号名称</th><th style="width:80px;text-align:center;">结果</th><th>信息</th></tr></thead><tbody>';
                    for (var i = 0; i < rows.length; i++) {
                        var r = rows[i];
                        var badge = r.success
                            ? '<span class="layui-badge layui-bg-green">成功</span>'
                            : '<span class="layui-badge layui-bg-red">失败</span>';
                        html += '<tr>';
                        html += '<td style="text-align:center;color:#999;">' + (i + 1) + '</td>';
                        html += '<td>' + (r.name || '-') + '</td>';
                        html += '<td style="text-align:center;">' + badge + '</td>';
                        html += '<td style="color:#666;font-size:12px;">' + (r.message || '-') + '</td>';
                        html += '</tr>';
                    }
                    html += '</tbody></table></div>';

                    layer.open({
                        type: 1,
                        title: '测试全部结果',
                        area: ['700px', '500px'],
                        shade: [0.5, '#000'],
                        shadeClose: 0,
                        closeBtn: 1,
                        content: html
                    });
                    // 测试完成后刷新列表，同步最新状态
                    table.reload('accountTable');
                } else {
                    layer.msg(res.message || '测试全部失败', { icon: 2, time: 2000 });
                }
            },
            error: function (xhr) {
                layer.close(loadIdx);
                if (xhr.status === 401) return;
                var msg = '请求失败';
                try {
                    var er = JSON.parse(xhr.responseText);
                    if (er.message) msg = er.message;
                } catch (e) {}
                layer.msg(msg, { icon: 2, time: 2000 });
            }
        });
    });

    // 双击行：展示账号详细信息
    table.on('rowDouble(accountTable)', function (obj) {
        showAccountDetail(obj.data);
    });

    // 工具条事件
    table.on('tool(accountTable)', function (obj) {
        var data = obj.data;
        if (obj.event === 'viewQuota') {
            // 查看账号耗尽模型详情
            showQuotaDetail(data);
        } else if (obj.event === 'edit') {
            layer.open({
                type: 2,
                title: '编辑账号 - ' + (data.name || ''),
                area: ['550px', '500px'],
                shade: [0.5, '#000'],
                shadeClose: 0,
                closeBtn: 1,
                content: '/admin/cmspro/opencode/accounts/' + data.id + '/edit',
                end: function () {
                    reloadTable();
                }
            });
        } else if (obj.event === 'reauth') {
            // 重新配置：打开账号编辑弹窗，引导重新填写 API Key
            layer.open({
                type: 2,
                title: '重新配置 - ' + (data.name || ''),
                area: ['550px', '500px'],
                shade: [0.5, '#000'],
                shadeClose: 0,
                closeBtn: 1,
                content: '/admin/cmspro/opencode/accounts/' + data.id + '/edit',
                end: function () {
                    reloadTable();
                }
            });
        } else if (obj.event === 'priority' || obj.event === 'unpriority') {
            // 设置/取消优先使用
            var isPriority = obj.event === 'priority';
            var actionText = isPriority ? '设为优先使用' : '取消优先使用';
            layer.confirm(
                '确定将账号「' + (data.name || '') + '」' + actionText + '？',
                { icon: 3, title: '确认操作' },
                function (idx) {
                    layer.close(idx);
                    $.ajax({
                        url: '/admin/cmspro/opencode/accounts/' + data.id + '/priority',
                        type: 'PUT',
                        contentType: 'application/json',
                        data: JSON.stringify({ priority: isPriority ? 1 : 0 }),
                        dataType: 'json',
                        success: function (res) {
                            if (res.code === 0 || res.success) {
                                layer.msg(res.message || (actionText + '成功'), { icon: 1, time: 1500 }, function () {
                                    table.reload('accountTable');
                                });
                            } else {
                                layer.msg(res.message || (actionText + '失败'), { icon: 2 });
                            }
                        },
                        error: function (xhr) {
                            if (xhr.status === 401) return;
                            var msg = '请求失败';
                            try {
                                var er = JSON.parse(xhr.responseText);
                                if (er.message) msg = er.message;
                            } catch (e) {}
                            layer.msg(msg, { icon: 2 });
                        }
                    });
                }
            );
        } else if (obj.event === 'test') {
            var loadIdx = layer.load(1, { shade: [0.3, '#000'] });
            $.ajax({
                url: '/admin/cmspro/opencode/accounts/' + data.id + '/test',
                type: 'POST',
                dataType: 'json',
                success: function (res) {
                    layer.close(loadIdx);
                    if (res.success) {
                        // 测试成功：仅提示，不刷新列表
                        layer.msg(res.message || '连通性测试成功', { icon: 1, time: 1500 });
                    } else {
                        // 测试失败：提示并刷新列表，同步展示认证失败等状态变化
                        layer.msg(res.message || '连通性测试失败', { icon: 2, time: 2000 }, function () {
                            table.reload('accountTable');
                        });
                    }
                },
                error: function (xhr) {
                    layer.close(loadIdx);
                    var msg = '请求失败';
                    try {
                        var er = JSON.parse(xhr.responseText);
                        if (er.message) msg = er.message;
                    } catch (e) {}
                    layer.msg(msg, { icon: 2, time: 3000 });
                }
            });
        } else if (obj.event === 'del') {
            layer.confirm('确定删除账号「' + (data.name || '') + '」？删除后无法恢复。', { icon: 3, title: '确认删除' }, function (idx) {
                layer.close(idx);
                var loadIdx = layer.load(1, { shade: [0.3, '#000'] });
                $.ajax({
                    url: '/admin/cmspro/opencode/accounts/' + data.id,
                    type: 'DELETE',
                    dataType: 'json',
                    success: function (res) {
                        layer.close(loadIdx);
                        if (res.success) {
                            layer.msg('删除成功', { icon: 1, time: 1000 }, function () {
                                reloadTable();
                            });
                        } else {
                            layer.msg(res.message || '删除失败', { icon: 2 });
                        }
                    },
                    error: function () {
                        layer.close(loadIdx);
                        layer.msg('请求失败', { icon: 2 });
                    }
                });
            });
        }
    });

    // 刷新表格（带存在性判断兜底）
    function reloadTable() {
        try {
            if (parent && parent.layui && parent.layui.table) {
                parent.layui.table.reload('accountTable');
            } else {
                table.reload('accountTable');
            }
        } catch (e) {
            table.reload('accountTable');
        }
    }

    // 显示账号详细信息（双击行触发）
    function showAccountDetail(d) {
        var statusMap = { 0: '禁用', 1: '启用', 2: '额度耗尽', 3: '认证失败' };
        var status = statusMap[d.status] || ('未知(' + d.status + ')');

        // 配置时长计算（对比 API Key 配置时间）
        var authInfo = '';
        if (d.auth_time) {
            var authTime = new Date(d.auth_time.replace(/-/g, '/'));
            var now = new Date();
            var diffMs = now - authTime;
            var diffMin = Math.floor(diffMs / 60000);
            var diffText = '';
            if (diffMin < 60) {
                diffText = diffMin + ' 分钟';
            } else if (diffMin < 1440) {
                diffText = Math.floor(diffMin / 60) + ' 小时 ' + (diffMin % 60) + ' 分钟';
            } else {
                diffText = Math.floor(diffMin / 1440) + ' 天 ' + Math.floor((diffMin % 1440) / 60) + ' 小时';
            }
            authInfo = '<tr><td style="width:140px;color:#999;">配置时间</td><td>' + (d.auth_time || '-') + '</td></tr>';
            authInfo += '<tr><td style="color:#999;">当前时间</td><td>' + formatNow() + '</td></tr>';
            authInfo += '<tr><td style="color:#999;">已用时长</td><td><b style="color:#FF5722;">' + diffText + '</b></td></tr>';
        } else {
            authInfo = '<tr><td style="color:#999;">配置时间</td><td>未记录</td></tr>';
        }

        var html = '<div style="padding:15px 20px;">';
        html += '<div style="margin-bottom:10px;color:#666;font-size:13px;">账号「<b style="color:#333;">' + (d.name || '') + '</b>」详细信息</div>';
        html += '<table class="layui-table" style="margin:0;">';
        html += '<tbody>';
        html += '<tr><td style="width:140px;color:#999;">ID</td><td>' + (d.id || '-') + '</td></tr>';
        html += '<tr><td style="color:#999;">账号名称</td><td>' + (d.name || '-') + '</td></tr>';
        html += '<tr><td style="color:#999;">状态</td><td>' + status + '</td></tr>';
        html += '<tr><td style="color:#999;">优先级</td><td>' + (d.priority === 1 ? '<span class="layui-badge layui-bg-red">优先</span>' : '普通') + '</td></tr>';
        html += '<tr><td style="color:#999;">调用次数</td><td>' + (d.call_count || 0) + '</td></tr>';
        html += '<tr><td style="color:#999;">最后使用时间</td><td>' + (d.last_used_at || '-') + '</td></tr>';
        html += '<tr><td style="color:#999;">创建时间</td><td>' + (d.create_time || '-') + '</td></tr>';
        html += '<tr><td style="color:#999;">更新时间</td><td>' + (d.update_time || '-') + '</td></tr>';
        html += authInfo;
        html += '<tr><td style="color:#999;">API Key</td><td style="font-family:monospace;font-size:12px;">' + (d.api_key_preview || '-') + '</td></tr>';
        html += '</tbody></table>';

        // 额度耗尽详情
        var quotas = d.quotas || [];
        if (quotas.length > 0) {
            html += '<div style="margin-top:15px;margin-bottom:8px;color:#666;font-size:13px;">额度耗尽 / 恢复时刻：</div>';
            html += '<table class="layui-table" style="margin:0;">';
            html += '<thead><tr><th>模型名称</th><th>真实模型ID</th><th style="width:170px;text-align:center;">恢复时刻</th></tr></thead><tbody>';
            for (var i = 0; i < quotas.length; i++) {
                var q = quotas[i];
                html += '<tr>';
                html += '<td><span class="layui-badge layui-bg-blue">' + (q.model_name || '-') + '</span></td>';
                html += '<td style="color:#666;font-family:monospace;font-size:12px;">' + (q.model_id || '-') + '</td>';
                html += '<td style="text-align:center;">' + (q.exhausted_at || '-') + '</td>';
                html += '</tr>';
            }
            html += '</tbody></table>';
        }

        html += '</div>';

        layer.open({
            type: 1,
            title: '账号详情 - ' + (d.name || ''),
            area: ['620px', '560px'],
            shade: [0.5, '#000'],
            shadeClose: 0,
            closeBtn: 1,
            content: html
        });
    }

    // 格式化当前时间为 Y-m-d H:i:s
    function formatNow() {
        var d = new Date();
        function p(n) { return n < 10 ? '0' + n : '' + n; }
        return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + p(d.getHours()) + ':' + p(d.getMinutes()) + ':' + p(d.getSeconds());
    }

    // 显示账号耗尽模型详情
    function showQuotaDetail(data) {
        var quotas = data.quotas || [];
        if (quotas.length === 0) {
            layer.msg('该账号暂无额度耗尽记录', { icon: 1 });
            return;
        }

        var html = '<div style="padding:15px 20px;">';
        html += '<div style="margin-bottom:10px;color:#666;font-size:13px;">';
        html += '账号「<b style="color:#333;">' + (data.name || '') + '</b>」共有 <b style="color:#FF5722;">' + quotas.length + '</b> 个模型额度耗尽';
        html += '</div>';
        html += '<table class="layui-table" style="margin:0;">';
        html += '<thead><tr>';
        html += '<th style="width:50px;text-align:center;">#</th>';
        html += '<th>模型名称</th>';
        html += '<th>真实模型ID</th>';
        html += '<th style="width:100px;text-align:center;">总tokens</th>';
        html += '<th style="width:80px;text-align:center;">调用数</th>';
        html += '<th style="width:170px;text-align:center;">恢复时刻</th>';
        html += '</tr></thead><tbody>';
        for (var i = 0; i < quotas.length; i++) {
            var q = quotas[i];
            html += '<tr>';
            html += '<td style="text-align:center;color:#999;">' + (i + 1) + '</td>';
            html += '<td><span class="layui-badge layui-bg-blue">' + (q.model_name || '-') + '</span></td>';
            html += '<td style="color:#666;font-family:monospace;font-size:12px;">' + (q.model_id || '-') + '</td>';
            html += '<td style="text-align:center;">' + (q.total_tokens || 0) + '</td>';
            html += '<td style="text-align:center;">' + (q.call_count || 0) + '</td>';
            html += '<td style="text-align:center;">' + (q.exhausted_at || '-') + '</td>';
            html += '</tr>';
        }
        html += '</tbody></table>';
        html += '<div style="margin-top:10px;color:#999;font-size:12px;">';
        html += '<i class="fa fa-info-circle"></i> 到达恢复时刻后记录会被自动清除，恢复该账号+模型组合的可用性';
        html += '</div></div>';

        layer.open({
            type: 1,
            title: '耗尽模型详情',
            area: ['1000px', '500px'],
            shade: [0.5, '#000'],
            shadeClose: 0,
            closeBtn: 1,
            content: html
        });
    }
});
</script>
</body>
</html>