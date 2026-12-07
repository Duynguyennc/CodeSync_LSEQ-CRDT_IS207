<?php
/**
 * ApiController: Xu ly cac yeu cau AJAX (jQuery / fetch) cho Tim kiem, Snapshot, Thanh vien, Admin
 */
class ApiController extends Controller
{
    private function checkJsonCsrf(): void
    {
        $token = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
        if (!Auth::verifyCsrf($token)) {
            $this->json(['ok' => false, 'message' => 'CSRF token không hợp lệ.'], 403);
            exit;
        }
    }

    public function searchRooms(): void
    {
        $scope = $_GET['scope'] ?? 'public';
        $keyword = trim($_GET['q'] ?? '');
        $languageId = isset($_GET['language_id']) ? (int)$_GET['language_id'] : null;

        $roomModel = new Room();
        if ($scope === 'public') {
            $rooms = $roomModel->listPublic($keyword, $languageId ?: null, 50);
        } else {
            if (!Auth::check()) {
                $this->json(['ok' => false, 'message' => 'Chưa đăng nhập.'], 401);
                return;
            }
            $rooms = $roomModel->listByUser(Auth::id(), $keyword, $languageId ?: null, $scope);
        }

        $this->json([
            'ok' => true,
            'count' => count($rooms),
            'rooms' => $rooms,
        ]);
    }

    public function searchUsers(): void
    {
        if (!Auth::check()) {
            $this->json(['ok' => false, 'message' => 'Chưa đăng nhập.'], 401);
            return;
        }

        $q = trim($_GET['q'] ?? '');
        $roomId = isset($_GET['room_id']) ? (int)$_GET['room_id'] : null;
        if (mb_strlen($q) < 1) {
            $this->json(['ok' => true, 'users' => []]);
            return;
        }

        $userModel = new User();
        $users = $userModel->searchEmailAutocomplete($q, $roomId);
        $this->json(['ok' => true, 'users' => $users]);
    }

    public function listSnapshots(string $code): void
    {
        $roomModel = new Room();
        $room = $roomModel->findByCode($code);
        if (!$room) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy phòng.'], 404);
            return;
        }

        $snapModel = new Snapshot();
        $snapshots = $snapModel->listByRoom((int)$room['id']);
        $this->json(['ok' => true, 'snapshots' => $snapshots]);
    }

    public function saveSnapshot(string $code): void
    {
        if (!Auth::check()) {
            $this->json(['ok' => false, 'message' => 'Vui lòng đăng nhập để lưu Snapshot.'], 401);
            return;
        }
        $this->checkJsonCsrf();

        $roomModel = new Room();
        $room = $roomModel->findByCode($code);
        if (!$room) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy phòng.'], 404);
            return;
        }

        $rmModel = new RoomMember();
        $perm = Auth::isAdmin() ? 'owner' : $rmModel->getPermission((int)$room['id'], Auth::id());
        if (!in_array($perm, ['owner', 'editor'], true)) {
            $this->json(['ok' => false, 'message' => 'Bạn chỉ có quyền Xem, không thể lưu Snapshot.'], 403);
            return;
        }

        $raw = file_get_contents('php://input');
        $jsonBody = json_decode($raw ?: '', true);
        $label = trim($jsonBody['version_label'] ?? ($_POST['version_label'] ?? ''));
        $content = (string)($jsonBody['content'] ?? ($_POST['content'] ?? ''));

        if ($label === '') {
            $label = 'Lưu lúc ' . date('H:i d/m/Y');
        }

        $snapModel = new Snapshot();
        $snapId = $snapModel->create((int)$room['id'], Auth::id(), $label, $content);
        $created = $snapModel->findById($snapId);

        $this->json([
            'ok' => true,
            'message' => 'Đã lưu Snapshot xuống MySQL thành công!',
            'snapshot' => $created,
        ]);
    }

    public function getSnapshot(string $id): void
    {
        $snapModel = new Snapshot();
        $snap = $snapModel->findById((int)$id);
        if (!$snap) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy Snapshot.'], 404);
            return;
        }

        $roomModel = new Room();
        $room = $roomModel->findById((int)$snap['room_id']);
        if (!$room) {
            $this->json(['ok' => false, 'message' => 'Phòng không tồn tại.'], 404);
            return;
        }

        if ($room['visibility'] !== 'public') {
            if (!Auth::check()) {
                $this->json(['ok' => false, 'message' => 'Không có quyền truy cập.'], 401);
                return;
            }
            $rmModel = new RoomMember();
            if (!Auth::isAdmin() && $rmModel->getPermission((int)$room['id'], Auth::id()) === null) {
                $this->json(['ok' => false, 'message' => 'Không có quyền truy cập.'], 403);
                return;
            }
        }

        $this->json(['ok' => true, 'snapshot' => $snap]);
    }

    public function deleteSnapshot(string $id): void
    {
        if (!Auth::check()) {
            $this->json(['ok' => false, 'message' => 'Chưa đăng nhập.'], 401);
            return;
        }
        $this->checkJsonCsrf();

        $snapModel = new Snapshot();
        $snap = $snapModel->findById((int)$id);
        if (!$snap) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy Snapshot.'], 404);
            return;
        }

        $rmModel = new RoomMember();
        $perm = Auth::isAdmin() ? 'owner' : $rmModel->getPermission((int)$snap['room_id'], Auth::id());
        if ($perm !== 'owner' && (int)$snap['created_by'] !== Auth::id()) {
            $this->json(['ok' => false, 'message' => 'Bạn không có quyền xóa Snapshot này.'], 403);
            return;
        }

        $snapModel->delete((int)$id);
        $this->json(['ok' => true, 'message' => 'Đã xóa Snapshot.']);
    }

    public function updateMember(string $code): void
    {
        if (!Auth::check()) {
            $this->json(['ok' => false, 'message' => 'Chưa đăng nhập.'], 401);
            return;
        }
        $this->checkJsonCsrf();

        $roomModel = new Room();
        $room = $roomModel->findByCode($code);
        if (!$room) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy phòng.'], 404);
            return;
        }

        $rmModel = new RoomMember();
        $myPerm = Auth::isAdmin() ? 'owner' : $rmModel->getPermission((int)$room['id'], Auth::id());
        if ($myPerm !== 'owner') {
            $this->json(['ok' => false, 'message' => 'Chỉ chủ phòng mới được thay đổi quyền thành viên.'], 403);
            return;
        }

        $targetUserId = (int)($_POST['user_id'] ?? 0);
        $action = $_POST['action'] ?? 'update';
        $permission = ($_POST['permission'] ?? 'editor') === 'viewer' ? 'viewer' : 'editor';

        if ($targetUserId === (int)$room['owner_id']) {
            $this->json(['ok' => false, 'message' => 'Không thể thay đổi quyền của Chủ phòng gốc.'], 400);
            return;
        }

        if ($action === 'remove') {
            $rmModel->remove((int)$room['id'], $targetUserId);
            $this->json(['ok' => true, 'message' => 'Đã xóa thành viên khỏi phòng.']);
            return;
        }

        $rmModel->upsert((int)$room['id'], $targetUserId, $permission);
        $this->json(['ok' => true, 'message' => 'Đã cập nhật quyền thành viên.']);
    }

    public function adminSearchUsers(): void
    {
        if (!Auth::isAdmin()) {
            $this->json(['ok' => false, 'message' => 'Forbidden'], 403);
            return;
        }
        $keyword = trim($_GET['q'] ?? '');
        $roleId = isset($_GET['role_id']) ? (int)$_GET['role_id'] : null;
        $status = trim($_GET['status'] ?? '');

        $userModel = new User();
        $users = $userModel->search($keyword, $roleId ?: null, $status);
        $this->json(['ok' => true, 'users' => $users]);
    }

    public function adminSearchRooms(): void
    {
        if (!Auth::isAdmin()) {
            $this->json(['ok' => false, 'message' => 'Forbidden'], 403);
            return;
        }
        $keyword = trim($_GET['q'] ?? '');
        $langId = isset($_GET['language_id']) ? (int)$_GET['language_id'] : null;
        $status = trim($_GET['status'] ?? '');

        $roomModel = new Room();
        $rooms = $roomModel->listAllAdmin($keyword, $langId ?: null, $status);
        $this->json(['ok' => true, 'rooms' => $rooms]);
    }
}
