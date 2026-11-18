<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@if(isset($account) && $account)编辑账号@else新增账号@endif</title>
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
<form class="layui-form" lay-filter="accountForm">
    <input type="hidden" id="id" name="id" value="@if(isset($account) && $account){{ $account->id }}@endif">
    <div class="layui-row">
        <div class="layui-col-md12">
            <div class="layui-card-body layui-row">
                <div class="layui-col-md12">
                    <div class="layui-form-item">
                        <label class="layui-form-label">账号名称</label>
                        <div class="layui-input-block">
                            <input type="text" id="name" name="name" lay-verify="required" placeholder="仅作记录用，便于区分多个账号（如：工作号、小号A）" autocomplete="off" class="layui-input" value="@if(isset($account) && $account){{ $account->name }}@endif">
                        </div>
                    </div>
                    <div class="layui-form-item layui-form-text">
                        <label class="layui-form-label">API Key</label>
                        <div class="layui-input-block">
                            <input type="text" id="api_key" name="api_key" @if(!isset($account) || !$account)lay-verify="required"@endif placeholder="@if(isset($account) && $account)留空表示不修改 API Key@else请粘贴 OpenCode API Key（oc_sk_ 开头）@endif" autocomplete="off" class="layui-input" value="@if(isset($account) && $account){{ $account->api_key }}@endif">
                            <div style="margin-top:4px;color:#999;font-size:12px;">
                                <i class="fa fa-info-circle"></i>
                                @if(isset($account) && $account)
                                已回显当前 API Key，可直接查看或修改；留空则保持不变
                                @else
                                OpenCode 使用长期有效的静态 API Key，无需授权流程
                                @endif
                            </div>
                        </div>
                    </div>
                    <div class="layui-form-item">
                        <label class="layui-form-label">状态</label>
                        <div class="layui-input-block">
                            <select name="status" id="status">
                                <option value="1" {{ ((isset($account) && $account && (int)$account->status === 1) || (!isset($account) || !$account)) ? 'selected' : '' }}>启用</option>
                                <option value="0" {{ (isset($account) && $account && (int)$account->status === 0) ? 'selected' : '' }}>禁用</option>
                                <option value="3" {{ (isset($account) && $account && (int)$account->status === 3) ? 'selected' : '' }}>认证失败</option>
                            </select>
                        </div>
                    </div>
                    @if(isset($account) && $account)
                    <div class="layui-form-item">
                        <label class="layui-form-label">上次使用代理</label>
                        <div class="layui-input-block">
                            <input type="text" class="layui-input" value="{{ $account->last_proxy_ip ?: '暂无记录（尚未分配过代理 IP）' }}" disabled>
                            <div style="margin-top:4px;color:#999;font-size:12px;"><i class="fa fa-info-circle"></i> 账号恢复后优先分配此代理 IP，仅作展示</div>
                        </div>
                    </div>
                    @endif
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

    // 提交
    form.on('submit(save)', function (data) {
        var url = isEdit ? '/admin/cmspro/opencode/accounts/' + editId : '/admin/cmspro/opencode/accounts';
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
                                parent.layui.table.reload('accountTable');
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