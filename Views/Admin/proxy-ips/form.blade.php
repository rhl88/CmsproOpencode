<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ isset($proxyIp) && $proxyIp ? '编辑代理 IP' : '新增代理 IP' }}</title>
    <link rel="stylesheet" href="{{ asset('CmsProUi/component/pear/css/pear.css') }}">
    <link rel="stylesheet" href="{{ asset('CmsProUi/font-awesome/4.7.0/css/font-awesome.min.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/admin.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/variables.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/reset.css') }}">
    <style>
        html, body { height: 100%; margin: 0; padding: 0; overflow: hidden; }
        *, *::before, *::after { box-sizing: border-box; }
        .layui-form { height: 100%; }
        .layui-form > .layui-row { height: calc(100vh - 52px); overflow-y: auto; padding: 15px; margin: 0; }
        .bottom { height: 52px; background: #fff; border-top: 1px solid #e6e6e6; text-align: right; }
        .bottom .button-container { display: inline-block; line-height: 52px; padding-right: 15px; }
        .bottom .button-container button { margin-left: 10px; }
        .layui-form-label { white-space: nowrap; }
    </style>
</head>
<body>
<form class="layui-form" lay-filter="proxyForm">
    <input type="hidden" id="id" name="id" value="@if(isset($proxyIp) && $proxyIp){{ $proxyIp->id }}@endif">
    <div class="layui-row">
        <div class="layui-col-md12">
            <div class="layui-card-body layui-row">
                <div class="layui-col-md12">
                    <div class="layui-form-item">
                        <label class="layui-form-label">主机地址</label>
                        <div class="layui-input-block">
                            <input type="text" id="host" name="host" lay-verify="required" placeholder="代理服务器 IP 或域名，如 127.0.0.1 或 proxy.example.com" autocomplete="off" class="layui-input" value="@if(isset($proxyIp) && $proxyIp){{ $proxyIp->host }}@endif">
                        </div>
                    </div>
                    <div class="layui-form-item">
                        <label class="layui-form-label">端口</label>
                        <div class="layui-input-block">
                            <input type="number" id="port" name="port" lay-verify="required|port" placeholder="代理端口，如 1080 / 3128" autocomplete="off" class="layui-input" value="@if(isset($proxyIp) && $proxyIp){{ $proxyIp->port }}@endif">
                        </div>
                    </div>
                    <div class="layui-form-item">
                        <label class="layui-form-label">协议类型</label>
                        <div class="layui-input-block">
                            <select name="protocol" id="protocol">
                                <option value="http" {{ (!isset($proxyIp) || !$proxyIp || $proxyIp->protocol === 'http') ? 'selected' : '' }}>HTTP 代理</option>
                                <option value="https" {{ (isset($proxyIp) && $proxyIp && $proxyIp->protocol === 'https') ? 'selected' : '' }}>HTTPS 代理</option>
                                <option value="socks4" {{ (isset($proxyIp) && $proxyIp && $proxyIp->protocol === 'socks4') ? 'selected' : '' }}>SOCKS4 代理</option>
                                <option value="socks5" {{ (isset($proxyIp) && $proxyIp && $proxyIp->protocol === 'socks5') ? 'selected' : '' }}>SOCKS5 代理</option>
                                <option value="socks5h" {{ (isset($proxyIp) && $proxyIp && $proxyIp->protocol === 'socks5h') ? 'selected' : '' }}>SOCKS5H 代理</option>
                            </select>
                        </div>
                    </div>
                    <div class="layui-form-item">
                        <label class="layui-form-label">认证用户名</label>
                        <div class="layui-input-block">
                            <input type="text" id="username" name="username" placeholder="代理认证用户名（可选）" autocomplete="off" class="layui-input" value="@if(isset($proxyIp) && $proxyIp){{ $proxyIp->username }}@endif">
                        </div>
                    </div>
                    <div class="layui-form-item">
                        <label class="layui-form-label">认证密码</label>
                        <div class="layui-input-block">
                            <input type="password" id="password" name="password" placeholder="@if(isset($proxyIp) && $proxyIp)留空表示不修改@else代理认证密码（可选）@endif" autocomplete="off" class="layui-input">
                            <div style="margin-top:4px;color:#999;font-size:12px;"><i class="fa fa-lock"></i> 密码加密存储，仅用于构建代理认证信息</div>
                        </div>
                    </div>
                    <div class="layui-form-item">
                        <label class="layui-form-label">状态</label>
                        <div class="layui-input-block">
                            <select name="status" id="status">
                                <option value="1" {{ ((isset($proxyIp) && $proxyIp && (int)$proxyIp->status === 1) || (!isset($proxyIp) || !$proxyIp)) ? 'selected' : '' }}>启用</option>
                                <option value="0" {{ (isset($proxyIp) && $proxyIp && (int)$proxyIp->status === 0) ? 'selected' : '' }}>禁用</option>
                            </select>
                        </div>
                    </div>
                    <div class="layui-form-item layui-form-text">
                        <label class="layui-form-label">备注</label>
                        <div class="layui-input-block">
                            <textarea id="remark" name="remark" placeholder="可选，如：香港机房 / 住宅代理 / 运营商专线等" class="layui-textarea" rows="3">@if(isset($proxyIp) && $proxyIp){{ $proxyIp->remark }}@endif</textarea>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="bottom">
        <div class="button-container">
            <button type="submit" class="layui-btn layui-btn-normal layui-btn-sm" lay-submit lay-filter="save">
                <i class="layui-icon layui-icon-ok"></i> 提交
            </button>
            <button type="reset" class="layui-btn layui-btn-primary layui-btn-sm">
                <i class="layui-icon layui-icon-refresh"></i> 重置
            </button>
        </div>
    </div>
</form>

<script src="{{ asset('CmsProUi/component/layui/layui.js') }}"></script>
<script src="{{ asset('CmsProUi/component/pear/pear.js') }}"></script>
<script>
layui.use(['form', 'layer', 'jquery'], function () {
    var form = layui.form,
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

    var editId = $('#id').val();
    var isEdit = !!editId;

    form.render();

    // 端口校验
    form.verify({
        port: function (value) {
            if (value === '') return '端口不能为空';
            var port = parseInt(value, 10);
            if (isNaN(port) || port < 1 || port > 65535) return '端口必须为 1-65535 之间的整数';
        }
    });

    // 提交
    form.on('submit(save)', function (data) {
        var url = isEdit ? '/admin/cmspro/opencode/proxy-ips/' + editId : '/admin/cmspro/opencode/proxy-ips';
        var method = isEdit ? 'PUT' : 'POST';
        var loadIdx = layer.load(1, { shade: [0.3, '#000'] });
        $.ajax({
            url: url,
            type: method,
            dataType: 'json',
            data: data.field,
            success: function (res) {
                layer.close(loadIdx);
                if (res.success) {
                    layer.msg(res.message || (isEdit ? '编辑成功' : '新增成功'), { icon: 1, time: 1000 }, function () {
                        // 刷新父表格（带存在性判断兜底）
                        try {
                            if (parent && parent.layui && parent.layui.table) {
                                parent.layui.table.reload('proxyTable');
                            }
                        } catch (e) {
                            if (window.console) console.warn('刷新父表格失败:', e);
                        }
                        // 关闭弹窗
                        if (parent && parent.layui && parent.layui.layer) {
                            parent.layui.layer.closeAll();
                        }
                    });
                } else {
                    layer.msg(res.message || '操作失败', { icon: 2, time: 1500 });
                }
            },
            error: function (xhr) {
                layer.close(loadIdx);
                // 优先判断 401（已由 ajaxSetup 处理，此处兜底）
                if (xhr.status === 401) {
                    return;
                }
                var msg = '请求失败';
                try {
                    var er = JSON.parse(xhr.responseText);
                    if (er.message) msg = er.message;
                } catch (e) {}
                layer.msg(msg, { icon: 2, time: 1500 });
            }
        });
        return false;
    });
});
</script>
</body>
</html>