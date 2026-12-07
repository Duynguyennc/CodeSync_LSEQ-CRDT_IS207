<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="fw-bold mb-0">Quản lý Người dùng</h4>
  <button class="btn btn-primary btn-sm fw-semibold" data-bs-toggle="modal" data-bs-target="#createUserModal">
    <i class="bi bi-person-plus me-1"></i>Thêm tài khoản
  </button>
</div>

<div class="card border-0 shadow-sm mb-3">
  <div class="card-body">
    <form class="row g-2" method="GET" action="<?= e(url('admin/users')) ?>">
      <div class="col-md-5">
        <input type="text" id="adminUserSearchInput" name="q" class="form-control form-control-sm" value="<?= e($keyword) ?>" placeholder="Tìm tên hoặc email..." />
      </div>
      <div class="col-md-3">
        <select id="adminUserStatusFilter" name="status" class="form-select form-select-sm">
          <option value="">-- Tất cả trạng thái --</option>
          <option value="active" <?= $selectedStatus === 'active' ? 'selected' : '' ?>>Active</option>
          <option value="locked" <?= $selectedStatus === 'locked' ? 'selected' : '' ?>>Locked</option>
        </select>
      </div>
      <div class="col-md-2">
        <button type="submit" class="btn btn-outline-primary btn-sm w-100">Lọc</button>
      </div>
    </form>
  </div>
</div>

<div class="card border-0 shadow-sm">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0 small">
      <thead class="table-light">
        <tr>
          <th>ID</th>
          <th>Họ và tên</th>
          <th>Email</th>
          <th>Vai trò</th>
          <th>Số phòng tạo</th>
          <th>Trạng thái</th>
          <th class="text-end">Thao tác</th>
        </tr>
      </thead>
      <tbody id="adminUsersTableBody">
        <?php foreach ($users as $u): ?>
          <tr>
            <td>#<?= (int)$u['id'] ?></td>
            <td class="fw-semibold"><?= e($u['full_name']) ?></td>
            <td><?= e($u['email']) ?></td>
            <td>
              <form method="POST" action="<?= e(url('admin/users/' . $u['id'] . '/role')) ?>" class="d-inline">
                <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
                <select name="role_id" class="form-select form-select-sm w-auto d-inline" onchange="this.form.submit()" <?= (int)$u['id'] === Auth::id() ? 'disabled' : '' ?>>
                  <option value="2" <?= (int)$u['role_id'] === 2 ? 'selected' : '' ?>>user</option>
                  <option value="1" <?= (int)$u['role_id'] === 1 ? 'selected' : '' ?>>admin</option>
                </select>
              </form>
            </td>
            <td><?= (int)$u['owned_rooms_count'] ?></td>
            <td>
              <span class="badge text-bg-<?= $u['status'] === 'active' ? 'success' : 'danger' ?>"><?= e($u['status']) ?></span>
            </td>
            <td class="text-end">
              <?php if ((int)$u['id'] !== Auth::id()): ?>
                <form method="POST" action="<?= e(url('admin/users/' . $u['id'] . '/toggle')) ?>" class="d-inline">
                  <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
                  <button type="submit" class="btn btn-outline-warning btn-sm">
                    <?= $u['status'] === 'active' ? 'Khóa' : 'Mở' ?>
                  </button>
                </form>
                <form method="POST" action="<?= e(url('admin/users/' . $u['id'] . '/delete')) ?>" class="d-inline" onsubmit="return confirm('Xóa tài khoản này?');">
                  <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
                  <button type="submit" class="btn btn-outline-danger btn-sm">Xóa</button>
                </form>
              <?php else: ?>
                <span class="text-muted">Đang đăng nhập</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Create User Modal -->
<div class="modal fade" id="createUserModal" tabindex="-1">
  <div class="modal-dialog">
    <form class="modal-content" method="POST" action="<?= e(url('admin/users/create')) ?>">
      <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
      <div class="modal-header">
        <h5 class="modal-title fw-bold">Thêm tài khoản mới</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label fw-semibold">Họ và tên</label>
          <input type="text" name="full_name" class="form-control" required />
        </div>
        <div class="mb-3">
          <label class="form-label fw-semibold">Email</label>
          <input type="email" name="email" class="form-control" required />
        </div>
        <div class="mb-3">
          <label class="form-label fw-semibold">Mật khẩu mặc định</label>
          <input type="text" name="password" class="form-control" value="123456" required />
        </div>
        <div class="mb-0">
          <label class="form-label fw-semibold">Vai trò</label>
          <select name="role_id" class="form-select">
            <option value="2">User</option>
            <option value="1">Admin</option>
          </select>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Hủy</button>
        <button type="submit" class="btn btn-primary">Tạo tài khoản</button>
      </div>
    </form>
  </div>
</div>
