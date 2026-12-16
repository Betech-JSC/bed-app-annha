<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Kết nối BED CRM An Nha với AI</title>
    <style>
        :root {
            --bg: #f6f7f9;
            --surface: #ffffff;
            --border: #e2e6ec;
            --text: #18202c;
            --text-muted: #526074;
            --primary: #1b4b8a;
            --primary-hover: #143a6c;
            --danger-bg: #fef2f2;
            --danger-border: #fecaca;
            --danger-text: #991b1b;
            --badge-bg: #eff6ff;
            --badge-text: #1d4ed8;
        }
        * {
            box-sizing: border-box;
        }
        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px 16px;
            background: var(--bg);
            color: var(--text);
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            -webkit-font-smoothing: antialiased;
        }
        .card {
            width: 100%;
            max-width: 440px;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 14px;
            box-shadow: 0 10px 30px rgba(15, 23, 42, 0.06);
            padding: 28px 26px;
        }
        .brand {
            font-size: 13px;
            font-weight: 700;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            color: var(--primary);
            margin-bottom: 8px;
        }
        h1 {
            margin: 0 0 8px;
            font-size: 20px;
            line-height: 1.35;
            font-weight: 700;
            color: var(--text);
        }
        .subtitle {
            margin: 0 0 20px;
            font-size: 14px;
            line-height: 1.5;
            color: var(--text-muted);
        }
        .client-box {
            background: #f8fafc;
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 14px 16px;
            margin-bottom: 18px;
        }
        .client-name {
            font-size: 14px;
            font-weight: 600;
            color: var(--text);
            margin-bottom: 10px;
        }
        .scopes-title {
            font-size: 12px;
            font-weight: 600;
            color: var(--text-muted);
            text-transform: uppercase;
            letter-spacing: 0.04em;
            margin-bottom: 8px;
        }
        .scope-list {
            list-style: none;
            padding: 0;
            margin: 0;
            display: flex;
            flex-direction: column;
            gap: 6px;
        }
        .scope-item {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 13.5px;
            color: var(--text);
        }
        .scope-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: var(--primary);
            flex-shrink: 0;
        }
        .user-banner {
            background: var(--badge-bg);
            border: 1px solid #bfdbfe;
            color: var(--badge-text);
            border-radius: 10px;
            padding: 12px 14px;
            font-size: 13.5px;
            line-height: 1.45;
            margin-bottom: 18px;
        }
        .alert-error {
            background: var(--danger-bg);
            border: 1px solid var(--danger-border);
            color: var(--danger-text);
            border-radius: 10px;
            padding: 10px 14px;
            font-size: 13.5px;
            margin-bottom: 16px;
        }
        .field {
            margin-bottom: 14px;
        }
        label {
            display: block;
            font-size: 13px;
            font-weight: 600;
            color: var(--text);
            margin-bottom: 6px;
        }
        input[type="email"],
        input[type="password"] {
            width: 100%;
            padding: 10px 12px;
            font-size: 14px;
            color: var(--text);
            background: #ffffff;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            outline: none;
            transition: border-color 0.15s ease, box-shadow 0.15s ease;
        }
        input[type="email"]:focus,
        input[type="password"]:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(27, 75, 138, 0.14);
        }
        .actions {
            display: flex;
            flex-direction: column;
            gap: 10px;
            margin-top: 20px;
        }
        .btn {
            width: 100%;
            padding: 11px 16px;
            font-size: 14px;
            font-weight: 600;
            line-height: 1.25;
            border-radius: 8px;
            cursor: pointer;
            border: 1px solid transparent;
            transition: background-color 0.15s ease, border-color 0.15s ease;
        }
        .btn-primary {
            background: var(--primary);
            color: #ffffff;
        }
        .btn-primary:hover {
            background: var(--primary-hover);
        }
        .btn-secondary {
            background: #ffffff;
            color: var(--text-muted);
            border-color: var(--border);
        }
        .btn-secondary:hover {
            background: #f8fafc;
            color: var(--text);
        }
        .footnote {
            margin-top: 16px;
            font-size: 12px;
            line-height: 1.5;
            color: var(--text-muted);
            text-align: center;
        }
    </style>
</head>
<body>
    @php
        $scopeLabels = [
            'mcp:read' => 'Đọc dữ liệu CRM',
            'mcp:write' => 'Tạo / cập nhật dữ liệu (qua xác nhận)',
            'mcp:approve' => 'Phê duyệt quy trình (qua xác nhận)',
        ];
    @endphp

    <main class="card">
        <div class="brand">BED CRM An Nha</div>
        <h1>Kết nối BED CRM An Nha với AI</h1>
        <p class="subtitle">
            Ứng dụng AI đang yêu cầu quyền truy cập tài khoản BED CRM của bạn thông qua chuẩn OAuth 2.1.
        </p>

        <div class="client-box">
            <div class="client-name">Ứng dụng: {{ $client->client_name }}</div>
            <div class="scopes-title">Quyền được cấp</div>
            <ul class="scope-list">
                @foreach ($scopes as $scope)
                    <li class="scope-item">
                        <span class="scope-dot" aria-hidden="true"></span>
                        <span>{{ $scopeLabels[$scope] ?? $scope }}</span>
                    </li>
                @endforeach
            </ul>
        </div>

        @if ($errors->any())
            <div class="alert-error" role="alert">
                {{ $errors->first() }}
            </div>
        @endif

        <form method="POST" action="{{ route('mcp.oauth.authorize.approve') }}">
            @csrf
            <input type="hidden" name="client_id" value="{{ $params['client_id'] }}">
            <input type="hidden" name="redirect_uri" value="{{ $params['redirect_uri'] }}">
            <input type="hidden" name="response_type" value="{{ $params['response_type'] }}">
            <input type="hidden" name="scope" value="{{ $params['scope'] }}">
            <input type="hidden" name="state" value="{{ $params['state'] }}">
            <input type="hidden" name="code_challenge" value="{{ $params['code_challenge'] }}">
            <input type="hidden" name="code_challenge_method" value="{{ $params['code_challenge_method'] }}">
            <input type="hidden" name="resource" value="{{ $params['resource'] }}">

            @if ($currentUser)
                <div class="user-banner">
                    Đang đăng nhập: <strong>{{ $currentUser->name }}</strong> ({{ $currentUser->email }})
                </div>

                <div class="actions">
                    <button type="submit" name="decision" value="approve" class="btn btn-primary">
                        Cho phép kết nối
                    </button>
                    <button type="submit" name="decision" value="deny" class="btn btn-secondary">
                        Hủy
                    </button>
                </div>
            @else
                <div class="field">
                    <label for="email">Email tài khoản CRM</label>
                    <input
                        id="email"
                        type="email"
                        name="email"
                        value="{{ old('email') }}"
                        required
                        autocomplete="username"
                        placeholder="nhap-email@annha.vn"
                    >
                </div>

                <div class="field">
                    <label for="password">Mật khẩu</label>
                    <input
                        id="password"
                        type="password"
                        name="password"
                        required
                        autocomplete="current-password"
                        placeholder="••••••••"
                    >
                </div>

                <div class="actions">
                    <button type="submit" name="decision" value="approve" class="btn btn-primary">
                        Đăng nhập &amp; Cho phép kết nối
                    </button>
                    <button type="submit" name="decision" value="deny" class="btn btn-secondary" formnovalidate>
                        Hủy
                    </button>
                </div>
            @endif
        </form>

        <p class="footnote">
            Phiên kết nối áp dụng đầy đủ phân quyền dự án (RBAC) của tài khoản bạn trên BED CRM An Nha.
        </p>
    </main>
</body>
</html>
