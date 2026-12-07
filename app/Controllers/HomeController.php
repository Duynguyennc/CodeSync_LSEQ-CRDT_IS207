<?php
/**
 * HomeController: Trang chu va trang Kham pha cong dong (Guest)
 */
class HomeController extends Controller
{
    public function index(): void
    {
        $roomModel = new Room();
        $langModel = new Language();
        $userModel = new User();

        $publicRooms = $roomModel->listPublic('', null, 6);
        $languages = $langModel->allWithRoomCounts();
        $userStats = $userModel->countStats();

        $this->view('home/index', [
            'pageTitle' => 'CodeSync — Nền tảng Cộng tác Mã nguồn Thời gian thực (CRDT)',
            'publicRooms' => $publicRooms,
            'languages' => $languages,
            'userStats' => $userStats,
        ]);
    }

    public function explore(): void
    {
        $roomModel = new Room();
        $langModel = new Language();

        $keyword = trim($_GET['q'] ?? '');
        $langId = isset($_GET['language_id']) ? (int)$_GET['language_id'] : null;

        $rooms = $roomModel->listPublic($keyword, $langId ?: null, 50);
        $languages = $langModel->all();

        $this->view('home/explore', [
            'pageTitle' => 'Khám phá Phòng Công khai — CodeSync',
            'rooms' => $rooms,
            'languages' => $languages,
            'keyword' => $keyword,
            'selectedLanguageId' => $langId,
        ]);
    }
}
