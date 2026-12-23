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

    private function resolveRoomAccess(array $room): ?string
    {
        $user = Auth::user();
        if ($user) {
            if (($user['role_name'] ?? '') === 'admin') {
                return 'owner';
            }
            $rmModel = new RoomMember();
            $perm = $rmModel->getPermission((int)$room['id'], (int)$user['id']);
            if ($perm !== null) {
                return $perm;
            }
        }
        if ($room['visibility'] === 'public' && $room['status'] === 'active') {
            return 'viewer';
        }
        return null;
    }

    public function searchRooms(): void
    {
        $scope = $_GET['scope'] ?? 'public';
        $keyword = trim($_GET['q'] ?? '');
        $languageId = isset($_GET['language_id']) ? (int)$_GET['language_id'] : null;

        $roomModel = new Room();
        if ($scope === 'public') {
            $page = max(1, (int)($_GET['page'] ?? 1));
            $perPage = min(50, max(1, (int)($_GET['per_page'] ?? 12)));
            $total = $roomModel->countPublic($keyword, $languageId ?: null);
            $meta = paginate($total, $page, $perPage);
            $rooms = $roomModel->listPublic($keyword, $languageId ?: null, $meta['per_page'], $meta['offset']);
            $this->json([
                'ok' => true,
                'count' => count($rooms),
                'rooms' => $rooms,
                'pagination' => $meta,
            ]);
            return;
        }

        if (!Auth::check()) {
            $this->json(['ok' => false, 'message' => 'Chưa đăng nhập.'], 401);
            return;
        }
        $rooms = $roomModel->listByUser(Auth::id(), $keyword, $languageId ?: null, $scope);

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

        if ($this->resolveRoomAccess($room) === null) {
            $status = Auth::check() ? 403 : 401;
            $this->json(['ok' => false, 'message' => 'Bạn không có quyền truy cập phòng này.'], $status);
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

        if ($room['status'] === 'archived') {
            $this->json(['ok' => false, 'message' => 'Phòng đang ở trạng thái Lưu trữ (chỉ đọc), không thể lưu Snapshot mới.'], 403);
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
        $fileId = isset($jsonBody['file_id']) ? (int)$jsonBody['file_id'] : (isset($_POST['file_id']) ? (int)$_POST['file_id'] : 0);

        $validFileId = null;
        if ($fileId > 0) {
            $fileModel = new RoomFile();
            $targetFile = $fileModel->findById($fileId);
            if ($targetFile && (int)$targetFile['room_id'] === (int)$room['id'] && $targetFile['node_type'] === 'file') {
                $validFileId = $fileId;
                $fileModel->updateContent($fileId, $content);
            }
        }

        if ($label === '') {
            $label = 'Lưu lúc ' . date('H:i d/m/Y');
        }

        $snapModel = new Snapshot();
        $snapId = $snapModel->create((int)$room['id'], Auth::id(), $label, $content, $validFileId);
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

        if ($this->resolveRoomAccess($room) === null) {
            $status = Auth::check() ? 403 : 401;
            $this->json(['ok' => false, 'message' => 'Không có quyền truy cập.'], $status);
            return;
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

        $roomModel = new Room();
        $room = $roomModel->findById((int)$snap['room_id']);
        if (!$room) {
            $this->json(['ok' => false, 'message' => 'Phòng không tồn tại.'], 404);
            return;
        }

        if ($room['status'] === 'archived' && !Auth::isAdmin()) {
            $this->json(['ok' => false, 'message' => 'Phòng đã lưu trữ (chỉ đọc), không thể xóa Snapshot.'], 403);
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

    public function issueWsToken(string $code): void
    {
        $roomModel = new Room();
        $room = $roomModel->findByCode($code);
        if (!$room) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy phòng.'], 404);
            return;
        }

        $perm = $this->resolveRoomAccess($room);
        if ($perm === null) {
            $status = Auth::check() ? 403 : 401;
            $this->json(['ok' => false, 'message' => 'Không có quyền truy cập phòng này.'], $status);
            return;
        }

        $effectivePermission = ($room['status'] === 'archived') ? 'viewer' : $perm;
        $user = Auth::user();
        $displayName = $user ? $user['full_name'] : ('Khách-' . substr(session_id() ?: bin2hex(random_bytes(3)), 0, 4));
        $subId = $user ? ('user_' . $user['id']) : ('guest_' . substr(md5(session_id() ?: uniqid('', true)), 0, 6));

        $wsToken = Jwt::encode([
            'sub' => $subId,
            'user_id' => $user ? (int)$user['id'] : 0,
            'name' => $displayName,
            'room_code' => $room['room_code'],
            'permission' => $effectivePermission,
        ], JWT_SECRET, JWT_TTL);

        $this->json([
            'ok' => true,
            'wsToken' => $wsToken,
            'permission' => $effectivePermission,
        ]);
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
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = min(50, max(1, (int)($_GET['per_page'] ?? 15)));

        $userModel = new User();
        $total = $userModel->countSearch($keyword, $roleId ?: null, $status);
        $meta = paginate($total, $page, $perPage);
        $users = $userModel->search($keyword, $roleId ?: null, $status, $meta['per_page'], $meta['offset']);
        $this->json([
            'ok' => true,
            'users' => $users,
            'pagination' => $meta,
            'current_user_id' => Auth::id(),
        ]);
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
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = min(50, max(1, (int)($_GET['per_page'] ?? 15)));

        $roomModel = new Room();
        $total = $roomModel->countAllAdmin($keyword, $langId ?: null, $status);
        $meta = paginate($total, $page, $perPage);
        $rooms = $roomModel->listAllAdmin($keyword, $langId ?: null, $status, $meta['per_page'], $meta['offset']);
        $this->json([
            'ok' => true,
            'rooms' => $rooms,
            'pagination' => $meta,
        ]);
    }

    // =========================================================================
    // ROOM FILE TREE (VS Code Explorer) & MULTI-FILE IMPORT
    // =========================================================================

    private function readJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        $decoded = json_decode($raw ?: '', true);
        return is_array($decoded) ? $decoded : [];
    }

    private function isValidNodeName(string $name): bool
    {
        $trimmed = trim($name);
        if ($trimmed === '' || mb_strlen($trimmed, 'UTF-8') > 120) {
            return false;
        }
        if ($trimmed === '.' || $trimmed === '..') {
            return false;
        }
        return !preg_match('/[\/\\\\\x00-\x1F\x7F]/', $trimmed);
    }

    private function requireEditableRoom(string $code): ?array
    {
        if (!Auth::check()) {
            $this->json(['ok' => false, 'message' => 'Vui lòng đăng nhập để thao tác file.'], 401);
            return null;
        }
        $this->checkJsonCsrf();

        $roomModel = new Room();
        $room = $roomModel->findByCode($code);
        if (!$room) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy phòng.'], 404);
            return null;
        }
        if ($room['status'] === 'archived') {
            $this->json(['ok' => false, 'message' => 'Phòng đang ở trạng thái Lưu trữ (chỉ đọc).'], 403);
            return null;
        }
        $rmModel = new RoomMember();
        $perm = Auth::isAdmin() ? 'owner' : $rmModel->getPermission((int)$room['id'], Auth::id());
        if (!in_array($perm, ['owner', 'editor'], true)) {
            $this->json(['ok' => false, 'message' => 'Bạn chỉ có quyền Xem, không thể chỉnh sửa cây thư mục.'], 403);
            return null;
        }
        return $room;
    }

    public function listFiles(string $code): void
    {
        $roomModel = new Room();
        $room = $roomModel->findByCode($code);
        if (!$room) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy phòng.'], 404);
            return;
        }
        if ($this->resolveRoomAccess($room) === null) {
            $this->json(['ok' => false, 'message' => 'Bạn không có quyền truy cập phòng này.'], Auth::check() ? 403 : 401);
            return;
        }

        $fileModel = new RoomFile();
        $withContent = isset($_GET['with_content']) && $_GET['with_content'] === '1';
        if ($withContent) {
            $files = $fileModel->listFilesWithContent((int)$room['id']);
            $this->json(['ok' => true, 'files' => $files]);
            return;
        }

        $nodes = $fileModel->listByRoom((int)$room['id']);
        $this->json(['ok' => true, 'nodes' => $nodes]);
    }

    public function getFile(string $code, string $id): void
    {
        $roomModel = new Room();
        $room = $roomModel->findByCode($code);
        if (!$room) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy phòng.'], 404);
            return;
        }
        if ($this->resolveRoomAccess($room) === null) {
            $this->json(['ok' => false, 'message' => 'Bạn không có quyền truy cập phòng này.'], Auth::check() ? 403 : 401);
            return;
        }

        $fileModel = new RoomFile();
        $file = $fileModel->findById((int)$id);
        if (!$file || (int)$file['room_id'] !== (int)$room['id'] || $file['node_type'] !== 'file') {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy file trong phòng.'], 404);
            return;
        }
        $file['path'] = $fileModel->buildPath((int)$file['id']);

        $this->json(['ok' => true, 'file' => $file]);
    }

    public function createFileNode(string $code): void
    {
        $room = $this->requireEditableRoom($code);
        if (!$room) {
            return;
        }

        $body = $this->readJsonBody();
        $name = trim((string)($body['name'] ?? ($_POST['name'] ?? '')));
        $nodeType = ($body['node_type'] ?? ($_POST['node_type'] ?? 'file')) === 'folder' ? 'folder' : 'file';
        $rawParentId = $body['parent_id'] ?? ($_POST['parent_id'] ?? null);
        $parentId = ($rawParentId !== null && $rawParentId !== '' && (int)$rawParentId > 0) ? (int)$rawParentId : null;
        $content = (string)($body['content'] ?? ($_POST['content'] ?? ''));

        if (!$this->isValidNodeName($name)) {
            $this->json(['ok' => false, 'message' => 'Tên file/thư mục không hợp lệ.'], 400);
            return;
        }

        $fileModel = new RoomFile();
        if ($parentId !== null) {
            $parent = $fileModel->findById($parentId);
            if (!$parent || (int)$parent['room_id'] !== (int)$room['id'] || $parent['node_type'] !== 'folder') {
                $this->json(['ok' => false, 'message' => 'Thư mục cha không hợp lệ.'], 400);
                return;
            }
        }

        if ($fileModel->existsSibling((int)$room['id'], $parentId, $name)) {
            $this->json(['ok' => false, 'message' => "Đã tồn tại mục tên '{$name}' trong cùng thư mục."], 409);
            return;
        }

        $languageId = null;
        if ($nodeType === 'file') {
            $langModel = new Language();
            $languages = $langModel->all();
            $detected = RoomFile::detectLanguageByFilename($name, $languages);
            $languageId = $detected ? (int)$detected['id'] : (int)$room['language_id'];
        }

        $nodeId = $fileModel->createNode((int)$room['id'], $parentId, $name, $nodeType, $languageId, $content, Auth::id());
        $node = $fileModel->findById($nodeId);
        if ($node) {
            $node['path'] = $fileModel->buildPath($nodeId);
        }

        $this->json([
            'ok' => true,
            'message' => $nodeType === 'folder' ? "Đã tạo thư mục '{$name}'." : "Đã tạo file '{$name}'.",
            'node' => $node,
            'nodes' => $fileModel->listByRoom((int)$room['id']),
        ]);
    }

    public function saveFileContent(string $code, string $id): void
    {
        $room = $this->requireEditableRoom($code);
        if (!$room) {
            return;
        }

        $fileModel = new RoomFile();
        $file = $fileModel->findById((int)$id);
        if (!$file || (int)$file['room_id'] !== (int)$room['id'] || $file['node_type'] !== 'file') {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy file trong phòng.'], 404);
            return;
        }

        $body = $this->readJsonBody();
        $content = (string)($body['content'] ?? ($_POST['content'] ?? ''));
        if (strlen($content) > 512 * 1024) {
            $this->json(['ok' => false, 'message' => 'Nội dung file vượt quá giới hạn 512 KB.'], 413);
            return;
        }

        $fileModel->updateContent((int)$file['id'], $content);
        $this->json(['ok' => true, 'file_id' => (int)$file['id'], 'saved_at' => date('Y-m-d H:i:s')]);
    }

    public function renameFileNode(string $code, string $id): void
    {
        $room = $this->requireEditableRoom($code);
        if (!$room) {
            return;
        }

        $fileModel = new RoomFile();
        $node = $fileModel->findById((int)$id);
        if (!$node || (int)$node['room_id'] !== (int)$room['id']) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy file/thư mục.'], 404);
            return;
        }

        $body = $this->readJsonBody();
        $newName = trim((string)($body['name'] ?? ($_POST['name'] ?? '')));
        if (!$this->isValidNodeName($newName)) {
            $this->json(['ok' => false, 'message' => 'Tên mới không hợp lệ.'], 400);
            return;
        }

        $parentId = $node['parent_id'] !== null ? (int)$node['parent_id'] : null;
        if ($fileModel->existsSibling((int)$room['id'], $parentId, $newName, (int)$node['id'])) {
            $this->json(['ok' => false, 'message' => "Đã tồn tại mục tên '{$newName}' trong cùng thư mục."], 409);
            return;
        }

        if ($node['node_type'] === 'file') {
            $langModel = new Language();
            $detected = RoomFile::detectLanguageByFilename($newName, $langModel->all());
            $langId = $detected ? (int)$detected['id'] : (int)($node['language_id'] ?: $room['language_id']);
            $fileModel->rename((int)$node['id'], $newName, $langId, true);
        } else {
            $fileModel->rename((int)$node['id'], $newName);
        }

        $updated = $fileModel->findById((int)$node['id']);
        if ($updated) {
            $updated['path'] = $fileModel->buildPath((int)$node['id']);
        }

        $this->json([
            'ok' => true,
            'message' => "Đã đổi tên thành '{$newName}'.",
            'node' => $updated,
            'nodes' => $fileModel->listByRoom((int)$room['id']),
        ]);
    }

    public function deleteFileNode(string $code, string $id): void
    {
        $room = $this->requireEditableRoom($code);
        if (!$room) {
            return;
        }

        $fileModel = new RoomFile();
        $node = $fileModel->findById((int)$id);
        if (!$node || (int)$node['room_id'] !== (int)$room['id']) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy file/thư mục.'], 404);
            return;
        }

        if ($node['node_type'] === 'file' && $fileModel->countFilesInRoom((int)$room['id']) <= 1) {
            $this->json(['ok' => false, 'message' => 'Không thể xóa file cuối cùng trong phòng.'], 400);
            return;
        }

        $fileModel->delete((int)$node['id']);

        // Bao dam phong luon co it nhat 1 file
        $remaining = $fileModel->countFilesInRoom((int)$room['id']);
        if ($remaining === 0) {
            $fileModel->ensureDefaultFile($room, '');
        }

        $this->json([
            'ok' => true,
            'message' => "Đã xóa '{$node['name']}'.",
            'nodes' => $fileModel->listByRoom((int)$room['id']),
        ]);
    }

    public function importFolder(string $code): void
    {
        $room = $this->requireEditableRoom($code);
        if (!$room) {
            return;
        }

        $body = $this->readJsonBody();
        $rawFiles = $body['files'] ?? [];
        $rawBaseParent = $body['base_parent_id'] ?? null;
        $baseParentId = ($rawBaseParent !== null && $rawBaseParent !== '' && (int)$rawBaseParent > 0) ? (int)$rawBaseParent : null;

        if (!is_array($rawFiles) || empty($rawFiles)) {
            $this->json(['ok' => false, 'message' => 'Không có file mã nguồn hợp lệ nào để import.'], 400);
            return;
        }
        if (count($rawFiles) > 60) {
            $this->json(['ok' => false, 'message' => 'Tối đa 60 file mỗi lần import thư mục.'], 400);
            return;
        }

        $fileModel = new RoomFile();
        if ($baseParentId !== null) {
            $parent = $fileModel->findById($baseParentId);
            if (!$parent || (int)$parent['room_id'] !== (int)$room['id'] || $parent['node_type'] !== 'folder') {
                $baseParentId = null;
            }
        }

        $skipDirs = ['node_modules', '.git', '__pycache__', 'vendor', 'dist', 'build', '.vscode', '.idea', '.next'];
        $langModel = new Language();
        $languages = $langModel->all();

        $createdCount = 0;
        $updatedCount = 0;
        $skippedCount = 0;
        $firstFileId = null;

        foreach ($rawFiles as $item) {
            if (!is_array($item)) {
                $skippedCount++;
                continue;
            }
            $relPath = str_replace('\\', '/', trim((string)($item['path'] ?? '')));
            $relPath = ltrim($relPath, '/');
            $content = (string)($item['content'] ?? '');

            if ($relPath === '' || str_contains($relPath, '..') || str_contains($content, "\0") || strlen($content) > 512 * 1024) {
                $skippedCount++;
                continue;
            }
            if (!mb_check_encoding($content, 'UTF-8')) {
                $skippedCount++;
                continue;
            }
            if (str_starts_with($content, "\xEF\xBB\xBF")) {
                $content = substr($content, 3);
            }
            $content = str_replace(["\r\n", "\r"], "\n", $content);

            $segments = array_values(array_filter(explode('/', $relPath), fn($s) => $s !== ''));
            if (empty($segments)) {
                $skippedCount++;
                continue;
            }

            $bad = false;
            foreach ($segments as $idx => $seg) {
                if (!$this->isValidNodeName($seg)) {
                    $bad = true;
                    break;
                }
                if ($idx < count($segments) - 1 && in_array(strtolower($seg), $skipDirs, true)) {
                    $bad = true;
                    break;
                }
            }
            if ($bad) {
                $skippedCount++;
                continue;
            }

            $fileName = array_pop($segments);
            $currentParentId = $baseParentId;
            foreach ($segments as $folderName) {
                $existingFolder = $fileModel->findSibling((int)$room['id'], $currentParentId, $folderName, 'folder');
                if ($existingFolder) {
                    $currentParentId = (int)$existingFolder['id'];
                } else {
                    $currentParentId = $fileModel->createNode((int)$room['id'], $currentParentId, $folderName, 'folder', null, null, Auth::id());
                }
            }

            $existingFile = $fileModel->findSibling((int)$room['id'], $currentParentId, $fileName, 'file');
            if ($existingFile) {
                $fileModel->updateContent((int)$existingFile['id'], $content);
                $updatedCount++;
                if ($firstFileId === null) {
                    $firstFileId = (int)$existingFile['id'];
                }
            } else {
                $detected = RoomFile::detectLanguageByFilename($fileName, $languages);
                $langId = $detected ? (int)$detected['id'] : (int)$room['language_id'];
                $newId = $fileModel->createNode((int)$room['id'], $currentParentId, $fileName, 'file', $langId, $content, Auth::id());
                $createdCount++;
                if ($firstFileId === null) {
                    $firstFileId = $newId;
                }
            }
        }

        $this->json([
            'ok' => true,
            'message' => "Đã import xong: thêm {$createdCount} file, cập nhật {$updatedCount} file" . ($skippedCount > 0 ? ", bỏ qua {$skippedCount} mục." : '.'),
            'created' => $createdCount,
            'updated' => $updatedCount,
            'skipped' => $skippedCount,
            'first_file_id' => $firstFileId,
            'nodes' => $fileModel->listByRoom((int)$room['id']),
        ]);
    }

    // =========================================================================
    // SERVER-SIDE COMPILER / RUNNER (PHP XAMPP Sandbox & C++ Local/Wandbox)
    // =========================================================================

    private function removeDirRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = @scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDirRecursive($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function runProcessWithTimeout(array $cmd, string $cwd, string $stdin, int $timeoutSec = 4): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $start = microtime(true);
        $proc = @proc_open($cmd, $descriptors, $pipes, $cwd, null, ['bypass_shell' => true]);
        if (!is_resource($proc)) {
            return ['ok' => false, 'stdout' => '', 'stderr' => 'Không khởi tạo được tiến trình thực thi.', 'exit_code' => -1, 'time_ms' => 0];
        }

        if ($stdin !== '') {
            @fwrite($pipes[0], $stdin);
        }
        @fclose($pipes[0]);

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $maxOut = 64 * 1024;
        $timedOut = false;

        while (true) {
            $status = proc_get_status($proc);
            $outChunk = stream_get_contents($pipes[1]);
            $errChunk = stream_get_contents($pipes[2]);
            if ($outChunk !== false && $outChunk !== '') {
                $stdout .= $outChunk;
                if (strlen($stdout) > $maxOut) {
                    $stdout = substr($stdout, 0, $maxOut) . "\n...[Output truncated at 64 KB]";
                    proc_terminate($proc);
                    break;
                }
            }
            if ($errChunk !== false && $errChunk !== '') {
                $stderr .= $errChunk;
                if (strlen($stderr) > $maxOut) {
                    $stderr = substr($stderr, 0, $maxOut) . "\n...[Error output truncated at 64 KB]";
                    proc_terminate($proc);
                    break;
                }
            }

            if (!$status['running']) {
                break;
            }
            if ((microtime(true) - $start) >= $timeoutSec) {
                $timedOut = true;
                proc_terminate($proc);
                break;
            }
            usleep(15000);
        }

        @fclose($pipes[1]);
        @fclose($pipes[2]);
        $exitCode = proc_close($proc);
        $timeMs = (int)round((microtime(true) - $start) * 1000);

        if ($timedOut) {
            $stderr .= ($stderr !== '' ? "\n" : '') . "⏱ Quá thời gian thực thi (giới hạn {$timeoutSec}s).";
        }

        return [
            'ok' => true,
            'stdout' => $stdout,
            'stderr' => $stderr,
            'exit_code' => $timedOut ? 124 : $exitCode,
            'time_ms' => $timeMs,
        ];
    }

    private function findPhpCliBinary(): string
    {
        $candidates = [
            'C:\\xampp\\php\\php.exe',
            '/usr/local/bin/php',
            '/usr/bin/php',
        ];
        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }
        return PHP_BINARY;
    }

    private function findGppBinary(): ?string
    {
        $candidates = [
            'C:\\msys64\\ucrt64\\bin\\g++.exe',
            'C:\\msys64\\mingw64\\bin\\g++.exe',
            'C:\\MinGW\\bin\\g++.exe',
            '/usr/bin/g++',
        ];
        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }
        $whereCmd = DIRECTORY_SEPARATOR === '\\' ? 'where g++ 2>NUL' : 'command -v g++ 2>/dev/null';
        $found = trim((string)@shell_exec($whereCmd));
        if ($found !== '') {
            $lines = preg_split('/\r\n|\r|\n/', $found);
            if (!empty($lines[0]) && is_file(trim($lines[0]))) {
                return trim($lines[0]);
            }
        }
        return null;
    }

    public function runCode(string $code): void
    {
        $this->checkJsonCsrf();

        $roomModel = new Room();
        $room = $roomModel->findByCode($code);
        if (!$room) {
            $this->json(['ok' => false, 'message' => 'Không tìm thấy phòng.'], 404);
            return;
        }
        if ($this->resolveRoomAccess($room) === null) {
            $this->json(['ok' => false, 'message' => 'Bạn không có quyền chạy mã nguồn trong phòng này.'], Auth::check() ? 403 : 401);
            return;
        }

        $body = $this->readJsonBody();
        $language = strtolower(trim((string)($body['language'] ?? '')));
        $sourceCode = (string)($body['code'] ?? '');
        $stdin = (string)($body['stdin'] ?? '');
        $entryPath = ltrim(str_replace('\\', '/', trim((string)($body['entry_path'] ?? 'main'))), '/');
        if ($entryPath === '' || str_contains($entryPath, '..')) {
            $entryPath = $language === 'cpp' ? 'main.cpp' : 'main.php';
        }

        if (strlen($sourceCode) > 512 * 1024) {
            $this->json(['ok' => false, 'message' => 'Mã nguồn vượt quá 512 KB.'], 413);
            return;
        }

        $fileModel = new RoomFile();
        $roomFiles = $fileModel->listFilesWithContent((int)$room['id']);

        if ($language === 'php') {
            $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'codesync_php_' . bin2hex(random_bytes(6));
            @mkdir($tmpDir, 0700, true);
            try {
                foreach ($roomFiles as $rf) {
                    $rel = ltrim(str_replace('\\', '/', (string)$rf['path']), '/');
                    if ($rel === '' || str_contains($rel, '..')) {
                        continue;
                    }
                    $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
                    if (!in_array($ext, ['php', 'phtml', 'inc', 'txt', 'json'], true)) {
                        continue;
                    }
                    $target = $tmpDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                    $parentDir = dirname($target);
                    if (!is_dir($parentDir)) {
                        @mkdir($parentDir, 0700, true);
                    }
                    file_put_contents($target, (string)($rf['content'] ?? ''));
                }

                $entryFile = $tmpDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $entryPath);
                if (!is_dir(dirname($entryFile))) {
                    @mkdir(dirname($entryFile), 0700, true);
                }
                file_put_contents($entryFile, $sourceCode);

                $phpBin = $this->findPhpCliBinary();
                $disabled = 'exec,shell_exec,system,passthru,popen,proc_open,pcntl_exec,curl_exec,curl_multi_exec,unlink,rmdir,rename,chmod,chown,symlink,link,putenv,mail';
                $cmd = [
                    $phpBin,
                    '-d', 'display_errors=1',
                    '-d', 'error_reporting=E_ALL',
                    '-d', 'max_execution_time=3',
                    '-d', 'memory_limit=64M',
                    '-d', 'open_basedir=' . $tmpDir,
                    '-d', 'disable_functions=' . $disabled,
                    $entryFile,
                ];
                $res = $this->runProcessWithTimeout($cmd, $tmpDir, $stdin, 4);
                $res['engine'] = 'PHP 8.2 Local Sandbox';
                $this->json($res);
                return;
            } finally {
                $this->removeDirRecursive($tmpDir);
            }
        }

        if ($language === 'cpp') {
            $gppBin = $this->findGppBinary();
            if ($gppBin !== null) {
                $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'codesync_cpp_' . bin2hex(random_bytes(6));
                @mkdir($tmpDir, 0700, true);
                try {
                    foreach ($roomFiles as $rf) {
                        $rel = ltrim(str_replace('\\', '/', (string)$rf['path']), '/');
                        if ($rel === '' || str_contains($rel, '..')) {
                            continue;
                        }
                        $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
                        if (!in_array($ext, ['cpp', 'cc', 'cxx', 'c', 'h', 'hpp'], true)) {
                            continue;
                        }
                        $target = $tmpDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                        if (!is_dir(dirname($target))) {
                            @mkdir(dirname($target), 0700, true);
                        }
                        file_put_contents($target, (string)($rf['content'] ?? ''));
                    }

                    $entryFile = $tmpDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $entryPath);
                    if (!is_dir(dirname($entryFile))) {
                        @mkdir(dirname($entryFile), 0700, true);
                    }
                    file_put_contents($entryFile, $sourceCode);

                    $outBin = $tmpDir . DIRECTORY_SEPARATOR . (DIRECTORY_SEPARATOR === '\\' ? 'program.exe' : 'program');
                    $compile = $this->runProcessWithTimeout([$gppBin, '-std=c++17', '-O2', $entryFile, '-o', $outBin], $tmpDir, '', 10);
                    if (!$compile['ok'] || $compile['exit_code'] !== 0) {
                        $this->json([
                            'ok' => true,
                            'engine' => 'Local g++ (C++17)',
                            'stdout' => $compile['stdout'],
                            'stderr' => $compile['stderr'] ?: 'Biên dịch C++ thất bại.',
                            'exit_code' => $compile['exit_code'],
                            'time_ms' => $compile['time_ms'],
                        ]);
                        return;
                    }
                    $run = $this->runProcessWithTimeout([$outBin], $tmpDir, $stdin, 4);
                    $run['engine'] = 'Local g++ (C++17)';
                    $this->json($run);
                    return;
                } finally {
                    $this->removeDirRecursive($tmpDir);
                }
            }

            // Fallback: Wandbox online C++ compiler API (no local g++ needed)
            $extraCodes = [];
            foreach ($roomFiles as $rf) {
                $rel = ltrim(str_replace('\\', '/', (string)$rf['path']), '/');
                if ($rel === '' || $rel === $entryPath || str_contains($rel, '..')) {
                    continue;
                }
                $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
                if (in_array($ext, ['h', 'hpp', 'cpp', 'cc', 'c'], true)) {
                    $extraCodes[] = ['file' => $rel, 'code' => (string)($rf['content'] ?? '')];
                }
            }

            $payload = [
                'compiler' => 'gcc-head',
                'code' => $sourceCode,
                'stdin' => $stdin,
                'options' => 'warning,gnu++2b',
                'save' => false,
            ];
            if (!empty($extraCodes)) {
                $payload['codes'] = array_slice($extraCodes, 0, 10);
            }

            $start = microtime(true);
            $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE);
            $respRaw = false;
            $httpErr = '';

            if (function_exists('curl_init')) {
                $ch = curl_init('https://wandbox.org/api/compile.json');
                curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_HTTPHEADER => [
                        'Content-Type: application/json',
                        'Accept: application/json',
                        'User-Agent: CodeSync-IS207/1.0',
                    ],
                    CURLOPT_POSTFIELDS => $payloadJson,
                    CURLOPT_CONNECTTIMEOUT => 10,
                    CURLOPT_TIMEOUT => 25,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                ]);
                $execRes = curl_exec($ch);
                if ($execRes === false) {
                    $httpErr = curl_error($ch);
                } else {
                    $respRaw = $execRes;
                }
                curl_close($ch);
            } else {
                $ctx = stream_context_create([
                    'http' => [
                        'method' => 'POST',
                        'header' => "Content-Type: application/json\r\nAccept: application/json\r\nUser-Agent: CodeSync-IS207/1.0\r\n",
                        'content' => $payloadJson,
                        'timeout' => 25,
                        'ignore_errors' => true,
                    ],
                    'ssl' => [
                        'verify_peer' => true,
                        'verify_peer_name' => true,
                    ],
                ]);
                $respRaw = @file_get_contents('https://wandbox.org/api/compile.json', false, $ctx);
                if ($respRaw === false) {
                    $lastErr = error_get_last();
                    $httpErr = $lastErr['message'] ?? '';
                }
            }

            $timeMs = (int)round((microtime(true) - $start) * 1000);
            if ($respRaw === false) {
                $this->json([
                    'ok' => false,
                    'engine' => 'Wandbox C++ API',
                    'message' => 'Không kết nối được trình biên dịch C++ online (Wandbox).' . ($httpErr !== '' ? " Chi tiết: {$httpErr}" : ' Kiểm tra internet hoặc cài đặt MinGW g++ cục bộ.'),
                ], 502);
                return;
            }
            $data = json_decode($respRaw, true);
            if (!is_array($data)) {
                $this->json([
                    'ok' => false,
                    'engine' => 'Wandbox C++ API',
                    'message' => 'Phản hồi không hợp lệ từ Wandbox API.',
                ], 502);
                return;
            }
            $stderr = trim(((string)($data['compiler_error'] ?? '')) . "\n" . ((string)($data['program_error'] ?? '')));
            $stdout = (string)($data['program_output'] ?? '');
            $exitCode = isset($data['status']) ? (int)$data['status'] : 0;

            $this->json([
                'ok' => true,
                'engine' => 'Wandbox GCC (C++23)',
                'stdout' => $stdout,
                'stderr' => $stderr,
                'exit_code' => $exitCode,
                'time_ms' => $timeMs,
            ]);
            return;
        }

        $this->json(['ok' => false, 'message' => "Ngôn ngữ '{$language}' chạy trực tiếp trên trình duyệt hoặc chưa được hỗ trợ ở server."], 400);
    }
}
