<?php
/**
 * [MODÜL: ADAY NOTLARI]
 * Amaç: Ekip içi iletişimi sağlamak için aday notlarını getirir ve ekler.
 * GET /api/candidates/notes.php?candidate_id=...
 * POST /api/candidates/notes.php { candidate_id, content, application_id? }
 * PUT /api/candidates/notes.php { id, content }
 * DELETE /api/candidates/notes.php { id }
 */

require_once __DIR__ . '/../common.php';

$user = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_CANDIDATES);
$db = DbConnection::getInstance()->getConnection();

$method = $_SERVER['REQUEST_METHOD'];
$noteModel = new CandidateNote();

/**
 * Legacy uyumluluk:
 * Eski notlarda tek/çift HTML entity encode görülebilir (&#039; veya &amp;#039;).
 * En fazla 2 tur decode edip okunabilir metne çevirir.
 */
function decodeLegacyNoteContent(string $value): string
{
    $decoded = $value;
    for ($i = 0; $i < 2; $i++) {
        $next = html_entity_decode($decoded, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($next === $decoded) {
            break;
        }
        $decoded = $next;
    }
    return $decoded;
}

if ($method === 'GET') {
    // 1. GET: Adaya ait notları getir
    $candidateId = trim($_GET['candidate_id'] ?? '');
    $applicationId = trim($_GET['application_id'] ?? '');

    if (empty($candidateId)) {
        Response::error('Aday ID (candidate_id) gereklidir.', 400);
    }

    // Performance Note: LEFT JOIN with users to get author names. Indexed on candidate_id.
    $notesRaw = $noteModel->getNotesWithAuthors($candidateId, $applicationId ?: null);

    $notes = [];
    foreach ($notesRaw as $row) {
        $notes[] = [
            'id' => $row['id'],
            // Geriye dönük uyumluluk:
            // Eski kayıtlarda tek/çift encode edilmiş entity değerleri bulunabilir.
            'content' => decodeLegacyNoteContent((string)($row['content'] ?? '')),
            'is_system_log' => (bool) $row['is_system_log'],
            'created_at' => $row['created_at'],
            'author' => [
                'id' => $row['author_id'],
                'first_name' => explode(' ', $row['name'] ?? '')[0],
                'last_name' => implode(' ', array_slice(explode(' ', $row['name'] ?? ''), 1)),
                'avatar_url' => $row['avatar_url']
            ]
        ];
    }

    Response::success($notes);
} elseif ($method === 'POST') {
    // 2. POST: Yeni not ekle
    $data = getJsonInput();

    $candidateId = trim($data['candidate_id'] ?? '');
    $content = trim($data['content'] ?? '');
    $applicationId = trim($data['application_id'] ?? '');

    if (empty($candidateId) || empty($content)) {
        Response::error('Eksik bilgi: candidate_id ve content zorunludur.', 400);
    }

    // Not içeriğini ham metin olarak saklarız.
    // Güvenli render katmanda (React default escaping) yapılır.
    $authorId = $user['id'];

    try {
        $validData = [
            'candidate_id' => $candidateId,
            'application_id' => $applicationId ?: null,
            'author_id' => $authorId,
            'content' => $content
        ];

        $noteId = $noteModel->createNote($validData);

        if ($noteId) {
            Response::success([
                'id' => $noteId,
                'message' => 'Not başarıyla eklendi.',
                'created_at' => date('Y-m-d H:i:s')
            ]);
        } else {
            Response::error('Kayıt oluşturulamadı.', 500);
        }
    } catch (PDOException $e) {
        if ($e->getCode() == 23000) {
            // Foreign Key Constraint Fails (Örn: Aday veritabanında bulunamadığında)
            Response::error('İşlem yapılamadı: İlgili aday sistemde bulunamadı veya silinmiş olabilir.', 404);
        }
        Response::error('Kayıt oluşturulurken bir veritabanı hatası oluştu.', 500);
    } catch (Exception $e) {
        Response::error('Kayıt sırasında beklenmeyen bir hata oluştu.', 500);
    }
} elseif ($method === 'PUT') {
    // 3. PUT: Kendi notunu güncelle
    $data = getJsonInput();
    $noteId = trim($data['id'] ?? '');
    $content = trim($data['content'] ?? '');

    if (empty($noteId) || empty($content)) {
        Response::error('Eksik bilgi: id ve content zorunludur.', 400);
    }

    $checkStmt = $db->prepare("
        SELECT id, author_id, is_system_log, deleted_at
        FROM candidate_notes
        WHERE id = :id
        LIMIT 1
    ");
    $checkStmt->execute([':id' => $noteId]);
    $note = $checkStmt->fetch(PDO::FETCH_ASSOC);

    if (!$note || !empty($note['deleted_at'])) {
        Response::error('Not bulunamadı.', 404);
    }

    if ((int)($note['is_system_log'] ?? 0) === 1) {
        Response::error('Sistem notları düzenlenemez.', 403);
    }

    if (($note['author_id'] ?? '') !== ($user['id'] ?? '')) {
        Response::error('Bu notu düzenleme yetkiniz yok.', 403);
    }

    $updateStmt = $db->prepare("
        UPDATE candidate_notes
        SET content = :content, updated_at = CURRENT_TIMESTAMP
        WHERE id = :id AND author_id = :author_id AND deleted_at IS NULL
    ");
    $updateStmt->execute([
        ':content' => $content,
        ':id' => $noteId,
        ':author_id' => $user['id']
    ]);

    if ($updateStmt->rowCount() < 1) {
        Response::error('Not güncellenemedi.', 500);
    }

    Response::success([
        'id' => $noteId,
        'content' => $content,
        'updated_at' => date('Y-m-d H:i:s')
    ], 'Not güncellendi.');
} elseif ($method === 'DELETE') {
    // 4. DELETE: Kendi notunu sil
    $data = getJsonInput();
    $noteId = trim($data['id'] ?? '');

    if (empty($noteId)) {
        Response::error('Not ID (id) gereklidir.', 400);
    }

    $checkStmt = $db->prepare("
        SELECT id, author_id, is_system_log, deleted_at
        FROM candidate_notes
        WHERE id = :id
        LIMIT 1
    ");
    $checkStmt->execute([':id' => $noteId]);
    $note = $checkStmt->fetch(PDO::FETCH_ASSOC);

    if (!$note || !empty($note['deleted_at'])) {
        Response::error('Not bulunamadı.', 404);
    }

    if ((int)($note['is_system_log'] ?? 0) === 1) {
        Response::error('Sistem notları silinemez.', 403);
    }

    if (($note['author_id'] ?? '') !== ($user['id'] ?? '')) {
        Response::error('Bu notu silme yetkiniz yok.', 403);
    }

    $stmt = $db->prepare("UPDATE candidate_notes SET deleted_at = CURRENT_TIMESTAMP WHERE id = :id AND author_id = :author_id");
    $stmt->execute([
        ':id' => $noteId,
        ':author_id' => $user['id']
    ]);

    if ($stmt->rowCount() < 1) {
        Response::error('Not silinemedi.', 500);
    }

    Response::success(null, 'Not silindi.');
} else {
    Response::error('Method Not Allowed', 405);
}
