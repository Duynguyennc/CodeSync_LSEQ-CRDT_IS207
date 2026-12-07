<div class="row g-4">
  <div class="col-lg-4">
    <div class="card border-0 shadow-sm">
      <div class="card-header bg-white fw-bold">Thêm ngôn ngữ mới</div>
      <div class="card-body">
        <form method="POST" action="<?= e(url('admin/languages/create')) ?>">
          <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
          <div class="mb-2">
            <label class="form-label small fw-semibold">Tên ngôn ngữ</label>
            <input type="text" name="name" class="form-control form-control-sm" required placeholder="TypeScript" />
          </div>
          <div class="mb-2">
            <label class="form-label small fw-semibold">Slug</label>
            <input type="text" name="slug" class="form-control form-control-sm" required placeholder="typescript" />
          </div>
          <div class="mb-2">
            <label class="form-label small fw-semibold">CodeMirror Mode</label>
            <input type="text" name="codemirror_mode" class="form-control form-control-sm" value="javascript" required />
          </div>
          <div class="mb-2">
            <label class="form-label small fw-semibold">Đuôi file</label>
            <input type="text" name="file_ext" class="form-control form-control-sm" value=".ts" required />
          </div>
          <div class="mb-3">
            <label class="form-label small fw-semibold">Màu Badge</label>
            <input type="color" name="badge_color" class="form-control form-control-color form-control-sm" value="#3178c6" />
          </div>
          <button type="submit" class="btn btn-primary btn-sm w-100 fw-semibold">Thêm ngôn ngữ</button>
        </form>
      </div>
    </div>
  </div>

  <div class="col-lg-8">
    <div class="card border-0 shadow-sm">
      <div class="card-header bg-white fw-bold">Danh sách Ngôn ngữ lập trình</div>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 small">
          <thead class="table-light">
            <tr><th>Tên</th><th>Mode</th><th>Đuôi</th><th>Số phòng</th><th class="text-end">Thao tác</th></tr>
          </thead>
          <tbody>
            <?php foreach ($languages as $lang): ?>
              <tr>
                <td><span class="badge" style="background-color:<?= e($lang['badge_color']) ?>;"><?= e($lang['name']) ?></span></td>
                <td><code><?= e($lang['codemirror_mode']) ?></code></td>
                <td><code><?= e($lang['file_ext']) ?></code></td>
                <td><?= (int)$lang['room_count'] ?></td>
                <td class="text-end">
                  <form method="POST" action="<?= e(url('admin/languages/' . $lang['id'] . '/delete')) ?>" class="d-inline" onsubmit="return confirm('Xóa ngôn ngữ này?');">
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
  </div>
</div>
