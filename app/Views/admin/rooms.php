<div class="d-flex justify-content-between align-items-center mb-3">
  <h4 class="fw-bold mb-0">Quản lý Phòng cộng tác</h4>
</div>

<div class="card border-0 shadow-sm mb-3">
  <div class="card-body">
    <form class="row g-2" method="GET" action="<?= e(url('admin/rooms')) ?>">
      <div class="col-md-5">
        <input type="text" name="q" class="form-control form-control-sm" value="<?= e($keyword) ?>" placeholder="Tìm tên phòng, mã phòng, chủ phòng..." />
      </div>
      <div class="col-md-3">
        <select name="language_id" class="form-select form-select-sm">
          <option value="">-- Tất cả ngôn ngữ --</option>
          <?php foreach ($languages as $lang): ?>
            <option value="<?= (int)$lang['id'] ?>" <?= (int)$selectedLanguageId === (int)$lang['id'] ? 'selected' : '' ?>><?= e($lang['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2">
        <select name="status" class="form-select form-select-sm">
          <option value="">-- Trạng thái --</option>
          <option value="active" <?= $selectedStatus === 'active' ? 'selected' : '' ?>>Active</option>
          <option value="archived" <?= $selectedStatus === 'archived' ? 'selected' : '' ?>>Archived</option>
        </select>
      </div>
      <div class="col-md-2">
        <button type="submit" class="btn btn-outline-primary btn-sm w-100">Tìm kiếm</button>
      </div>
    </form>
  </div>
</div>

<div class="card border-0 shadow-sm">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0 small">
      <thead class="table-light">
        <tr>
          <th>Mã phòng</th>
          <th>Tiêu đề</th>
          <th>Ngôn ngữ</th>
          <th>Chủ phòng</th>
          <th>Chế độ</th>
          <th>Trạng thái</th>
          <th class="text-end">Thao tác</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rooms as $r): ?>
          <tr>
            <td><code><?= e($r['room_code']) ?></code></td>
            <td class="fw-semibold">
              <a href="<?= e(url('rooms/' . $r['room_code'])) ?>" class="text-decoration-none"><?= e($r['title']) ?></a>
            </td>
            <td><span class="badge" style="background-color:<?= e($r['badge_color']) ?>;"><?= e($r['language_name']) ?></span></td>
            <td><?= e($r['owner_name']) ?></td>
            <td><span class="badge text-bg-<?= $r['visibility'] === 'public' ? 'success' : 'secondary' ?>"><?= e($r['visibility']) ?></span></td>
            <td><span class="badge text-bg-<?= $r['status'] === 'active' ? 'info' : 'dark' ?>"><?= e($r['status']) ?></span></td>
            <td class="text-end">
              <form method="POST" action="<?= e(url('admin/rooms/' . $r['id'] . '/toggle')) ?>" class="d-inline">
                <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
                <button type="submit" class="btn btn-outline-warning btn-sm">
                  <?= $r['status'] === 'active' ? 'Lưu trữ' : 'Kích hoạt' ?>
                </button>
              </form>
              <form method="POST" action="<?= e(url('admin/rooms/' . $r['id'] . '/delete')) ?>" class="d-inline" onsubmit="return confirm('Xóa phòng này?');">
                <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
                <button type="submit" class="btn btn-outline-danger btn-sm">Xóa</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
