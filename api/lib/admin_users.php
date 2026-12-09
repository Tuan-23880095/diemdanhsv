<?php
declare(strict_types=1);

/**
 * api/lib/admin_users.php — Quản lý tài khoản giảng viên trên web (tab
 * "Giảng viên" của pages/admin.html). Đối chiếu docs/04-API-PHP.md mục 50.
 *
 * ĐỔI QUYẾT ĐỊNH 01/10/2026 (rule 3 — "tạo tài khoản giảng viên chỉ CLI"):
 * thầy chọn đưa lên web ngày 09/12/2026, kèm các chốt an toàn dưới đây.
 * tools/user.php và tools/set_password.php VẪN giữ làm đường dự phòng.
 *
 * Chốt an toàn:
 *   1. Chỉ ADMIN (require_role ['ADMIN']) — LECTURER gọi là bị từ chối dù
 *      biết tên action. Giao diện ẩn tab chỉ là phụ, server mới là chốt.
 *   2. Mọi thao tác GHI bắt ADMIN nhập lại MẬT KHẨU CỦA CHÍNH MÌNH
 *      (confirmPassword) — token bị lộ/máy quên đăng xuất cũng không tạo được
 *      tài khoản. Nhập sai bị đếm vào bucket 'admin_confirm_user'.
 *   3. Mật khẩu mới: thầy tự đặt (≥ 8 ký tự) hoặc server sinh 12 ký tự dễ đọc.
 *      Chỉ trả về MỘT lần trong phản hồi; CSDL chỉ giữ password_hash();
 *      audit_log KHÔNG bao giờ chứa mật khẩu.
 *   4. Không xoá tài khoản — chỉ khoá (INACTIVE), giữ lịch sử.
 *   5. Không khoá/hạ quyền/đặt lại mật khẩu CHÍNH MÌNH qua web (tránh tự nhốt
 *      mình ngoài); không bao giờ để hệ thống mất ADMIN đang hoạt động cuối.
 *   6. Đặt lại mật khẩu hoặc khoá → huỷ ngay mọi phiên đăng nhập của người đó.
 */

const ADMIN_USERS_ROLES     = ['ADMIN', 'LECTURER'];
const ADMIN_USERS_PW_ALPHA  = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789'; // bỏ 0/O, 1/l/I — giống tools/user.php
const ADMIN_USERS_PW_GEN_LEN = 12;
const ADMIN_USERS_PW_MIN    = 8;
const ADMIN_USERS_PW_MAX    = 72;   // bcrypt chỉ dùng 72 byte đầu

/** Sinh mật khẩu ngẫu nhiên dễ đọc (random_int — an toàn mật mã). */
function admin_users_generate_password(): string
{
    $pw = '';
    $n = strlen(ADMIN_USERS_PW_ALPHA);
    for ($i = 0; $i < ADMIN_USERS_PW_GEN_LEN; $i++) {
        $pw .= ADMIN_USERS_PW_ALPHA[random_int(0, $n - 1)];
    }
    return $pw;
}

/**
 * Mật khẩu cho tài khoản: lấy từ $params['newPassword'] nếu thầy tự đặt,
 * để trống thì sinh ngẫu nhiên. Trả [mật khẩu, có phải sinh tự động].
 * @return array{0:string,1:bool}
 */
function admin_users_pick_password(array $params): array
{
    $pw = (string) ($params['newPassword'] ?? '');
    if ($pw === '') {
        return [admin_users_generate_password(), true];
    }
    if (mb_strlen($pw) < ADMIN_USERS_PW_MIN) {
        throw new RuntimeException('Mật khẩu phải có ít nhất ' . ADMIN_USERS_PW_MIN . ' ký tự (hoặc để trống để hệ thống tự sinh).');
    }
    if (strlen($pw) > ADMIN_USERS_PW_MAX) {
        throw new RuntimeException('Mật khẩu quá dài (tối đa ' . ADMIN_USERS_PW_MAX . ' ký tự).');
    }
    if (preg_match('/\s/u', $pw)) {
        throw new RuntimeException('Mật khẩu không được chứa khoảng trắng.');
    }
    return [$pw, false];
}

/**
 * Chốt 1 + 2: token phải là ADMIN, và với thao tác ghi phải nhập đúng mật
 * khẩu của chính ADMIN đó. Trả $me như require_role().
 * @return array{userId:string, role:string, name:string}
 */
function admin_users_require_admin(array $params, bool $confirm): array
{
    $me = require_role((string) ($params['token'] ?? ''), ['ADMIN']);
    if (!$confirm) {
        return $me;
    }

    $bucketKey = rate_limit_key('u:' . $me['userId']);
    rate_limit_guard('admin_confirm_user', $bucketKey);

    $pw = (string) ($params['confirmPassword'] ?? '');
    $ok = false;
    if ($pw !== '') {
        $st = db()->prepare('SELECT PasswordHash, Salt FROM users WHERE UserID = :id LIMIT 1');
        $st->execute(['id' => $me['userId']]);
        $row = $st->fetch();
        if ($row) {
            $hash = (string) $row['PasswordHash'];
            $ok = is_modern_hash($hash)
                ? password_verify($pw, $hash)
                : hash_equals($hash, legacy_sha256_hash($pw, (string) ($row['Salt'] ?? '')));
        }
    }
    if (!$ok) {
        rate_limit_record('admin_confirm_user', $bucketKey);
        log_audit($me['userId'], $me['role'], 'ADMIN_USER_CONFIRM_FAIL', 'USER', $me['userId']);
        throw new RuntimeException('Mật khẩu xác nhận của thầy/cô không đúng.');
    }
    return $me;
}

/** Tìm đúng một tài khoản theo UserID. */
function admin_users_load(string $userId): array
{
    $userId = trim($userId);
    if ($userId === '') {
        throw new RuntimeException('Thiếu mã tài khoản (userId).');
    }
    $st = db()->prepare('SELECT UserID, Username, FullName, Email, Role, Status FROM users WHERE UserID = :id LIMIT 1');
    $st->execute(['id' => $userId]);
    $u = $st->fetch();
    if (!$u || !in_array((string) $u['Role'], ADMIN_USERS_ROLES, true)) {
        throw new RuntimeException('Không tìm thấy tài khoản ' . $userId . '.');
    }
    return $u;
}

function admin_users_active_admins(PDO $pdo): int
{
    return (int) $pdo->query("SELECT COUNT(*) FROM users WHERE Role = 'ADMIN' AND Status = 'ACTIVE'")->fetchColumn();
}

function admin_users_kill_tokens(PDO $pdo, string $userId): void
{
    $pdo->prepare("DELETE FROM auth_tokens WHERE Kind = 'LECTURER' AND SubjectID = :id")->execute(['id' => $userId]);
}

/** Kiểm họ tên / email chung cho tạo mới và sửa. @return array{0:string,1:?string} */
function admin_users_clean_profile(array $params): array
{
    $fullName = trim(preg_replace('/\s+/u', ' ', (string) ($params['fullName'] ?? '')) ?? '');
    if (mb_strlen($fullName) < 2 || mb_strlen($fullName) > 120) {
        throw new RuntimeException('Họ tên bắt buộc, 2–120 ký tự.');
    }
    $email = trim((string) ($params['email'] ?? ''));
    if ($email === '') {
        $email = null;
    } elseif (strlen($email) > 160 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        throw new RuntimeException('Email không hợp lệ.');
    }
    return [$fullName, $email];
}

/* ------------------------------------------------------------------ */
/*  Action                                                              */
/* ------------------------------------------------------------------ */

/** adminListUsers — GET. ADMIN. Mọi tài khoản GV/ADMIN, KHÔNG trả hash. */
function action_admin_list_users(array $params): void
{
    $me = admin_users_require_admin($params, false);
    $rows = db()->query(
        "SELECT UserID, Username, FullName, Email, Role, Status, CreatedAt FROM users " .
        "WHERE Role IN ('LECTURER','ADMIN') ORDER BY Status ASC, Role ASC, FullName ASC"
    )->fetchAll();
    foreach ($rows as &$r) {
        $r['IsSelf'] = ((string) $r['UserID'] === $me['userId']);
    }
    unset($r);
    api_ok($rows);
}

/**
 * adminCreateUser — POST. ADMIN + confirmPassword.
 * Tham số: username, fullName, email?, role? (LECTURER mặc định), newPassword? (trống = tự sinh).
 * Trả { userId, username, password, generated } — mật khẩu chỉ trả lần này.
 */
function action_admin_create_user(array $params): void
{
    $me = admin_users_require_admin($params, true);

    $username = trim((string) ($params['username'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9._-]{3,60}$/', $username)) {
        throw new RuntimeException('Tên đăng nhập 3–60 ký tự, chỉ gồm chữ không dấu, số và . _ - (không khoảng trắng).');
    }
    [$fullName, $email] = admin_users_clean_profile($params);
    $role = strtoupper(trim((string) ($params['role'] ?? 'LECTURER')));
    if (!in_array($role, ADMIN_USERS_ROLES, true)) {
        throw new RuntimeException('Vai trò chỉ nhận LECTURER hoặc ADMIN.');
    }
    [$plain, $generated] = admin_users_pick_password($params);

    $userId = db_transaction(static function (PDO $pdo) use ($username, $fullName, $email, $role, $plain): string {
        $ex = $pdo->prepare('SELECT 1 FROM users WHERE Username = :u LIMIT 1');
        $ex->execute(['u' => $username]);
        if ($ex->fetchColumn() !== false) {
            throw new RuntimeException("Tên đăng nhập '$username' đã có. Chọn tên khác hoặc đặt lại mật khẩu cho tài khoản đó.");
        }
        $chk = $pdo->prepare('SELECT 1 FROM users WHERE UserID = :id');
        do {
            $id = 'U' . str_pad((string) random_int(0, 9999999), 7, '0', STR_PAD_LEFT); // cùng khuôn tools/user.php
            $chk->execute(['id' => $id]);
        } while ($chk->fetchColumn() !== false);

        $pdo->prepare(
            "INSERT INTO users (UserID, Username, FullName, Email, PasswordHash, Salt, Role, Status) " .
            "VALUES (:id, :u, :f, :e, :h, NULL, :r, 'ACTIVE')"
        )->execute([
            'id' => $id, 'u' => $username, 'f' => $fullName, 'e' => $email,
            'h' => password_hash($plain, PASSWORD_DEFAULT), 'r' => $role,
        ]);
        return $id;
    });

    log_audit($me['userId'], $me['role'], 'ADMIN_USER_CREATE', 'USER', $userId,
        ['username' => $username, 'role' => $role, 'generated' => $generated]);

    api_ok(['userId' => $userId, 'username' => $username, 'password' => $plain, 'generated' => $generated]);
}

/**
 * adminUpdateUser — POST. ADMIN + confirmPassword.
 * Sửa họ tên, email, vai trò (không đổi tên đăng nhập). Không tự hạ quyền mình.
 */
function action_admin_update_user(array $params): void
{
    $me = admin_users_require_admin($params, true);
    $u = admin_users_load((string) ($params['userId'] ?? ''));
    [$fullName, $email] = admin_users_clean_profile($params);
    $role = strtoupper(trim((string) ($params['role'] ?? $u['Role'])));
    if (!in_array($role, ADMIN_USERS_ROLES, true)) {
        throw new RuntimeException('Vai trò chỉ nhận LECTURER hoặc ADMIN.');
    }
    if ($role !== $u['Role'] && (string) $u['UserID'] === $me['userId']) {
        throw new RuntimeException('Không tự đổi vai trò của chính mình. Nhờ một quản trị viên khác.');
    }

    db_transaction(static function (PDO $pdo) use ($u, $fullName, $email, $role): void {
        if ($u['Role'] === 'ADMIN' && $role !== 'ADMIN' && $u['Status'] === 'ACTIVE' && admin_users_active_admins($pdo) <= 1) {
            throw new RuntimeException('Đây là quản trị viên đang hoạt động cuối cùng — không hạ quyền được.');
        }
        $pdo->prepare('UPDATE users SET FullName = :f, Email = :e, Role = :r WHERE UserID = :id')
            ->execute(['f' => $fullName, 'e' => $email, 'r' => $role, 'id' => $u['UserID']]);
        if ($role !== $u['Role']) {
            admin_users_kill_tokens($pdo, (string) $u['UserID']); // vai trò mới có hiệu lực từ lần đăng nhập sau
        }
    });

    log_audit($me['userId'], $me['role'], 'ADMIN_USER_UPDATE', 'USER', (string) $u['UserID'], [
        'roleFrom' => $u['Role'], 'roleTo' => $role,
        'nameChanged' => $fullName !== $u['FullName'], 'emailChanged' => $email !== $u['Email'],
    ]);
    api_ok(['userId' => $u['UserID']]);
}

/**
 * adminResetUserPassword — POST. ADMIN + confirmPassword.
 * Tham số: userId, newPassword? (trống = tự sinh). Huỷ mọi phiên của người đó.
 */
function action_admin_reset_user_password(array $params): void
{
    $me = admin_users_require_admin($params, true);
    $u = admin_users_load((string) ($params['userId'] ?? ''));
    if ((string) $u['UserID'] === $me['userId']) {
        throw new RuntimeException('Không đặt lại mật khẩu của chính mình ở đây (sẽ bị đăng xuất). Dùng tools/set_password.php hoặc nhờ quản trị viên khác.');
    }
    [$plain, $generated] = admin_users_pick_password($params);

    db_transaction(static function (PDO $pdo) use ($u, $plain): void {
        $pdo->prepare('UPDATE users SET PasswordHash = :h, Salt = NULL WHERE UserID = :id')
            ->execute(['h' => password_hash($plain, PASSWORD_DEFAULT), 'id' => $u['UserID']]);
        admin_users_kill_tokens($pdo, (string) $u['UserID']);
    });

    log_audit($me['userId'], $me['role'], 'ADMIN_USER_RESET_PASSWORD', 'USER', (string) $u['UserID'], ['generated' => $generated]);
    api_ok(['userId' => $u['UserID'], 'username' => $u['Username'], 'password' => $plain, 'generated' => $generated]);
}

/**
 * adminSetUserStatus — POST. ADMIN + confirmPassword.
 * Tham số: userId, status ACTIVE|INACTIVE. Khoá → huỷ phiên ngay.
 */
function action_admin_set_user_status(array $params): void
{
    $me = admin_users_require_admin($params, true);
    $u = admin_users_load((string) ($params['userId'] ?? ''));
    $status = strtoupper(trim((string) ($params['status'] ?? '')));
    if (!in_array($status, ['ACTIVE', 'INACTIVE'], true)) {
        throw new RuntimeException('Trạng thái chỉ nhận ACTIVE hoặc INACTIVE.');
    }
    if ((string) $u['UserID'] === $me['userId']) {
        throw new RuntimeException('Không tự khoá tài khoản của chính mình.');
    }
    if ($status === $u['Status']) {
        api_ok(['userId' => $u['UserID'], 'status' => $status, 'changed' => false]);
        return;
    }

    db_transaction(static function (PDO $pdo) use ($u, $status): void {
        if ($status === 'INACTIVE' && $u['Role'] === 'ADMIN' && admin_users_active_admins($pdo) <= 1) {
            throw new RuntimeException('Đây là quản trị viên đang hoạt động cuối cùng — không khoá được.');
        }
        $pdo->prepare('UPDATE users SET Status = :s WHERE UserID = :id')->execute(['s' => $status, 'id' => $u['UserID']]);
        if ($status === 'INACTIVE') {
            admin_users_kill_tokens($pdo, (string) $u['UserID']);
        }
    });

    log_audit($me['userId'], $me['role'], 'ADMIN_USER_SET_STATUS', 'USER', (string) $u['UserID'], ['from' => $u['Status'], 'to' => $status]);
    api_ok(['userId' => $u['UserID'], 'status' => $status, 'changed' => true]);
}
