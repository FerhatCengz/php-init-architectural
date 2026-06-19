<?php
/**
 * [MODÜL: STORAGE SERVİSİ]
 * Amaç: Yüksek seviyeli dosya işlemleri (SOLID - SRP)
 * Mimar Notu: RcloneService'i kullanır, iş mantığını yönetir.
 * Şirket/Aday bazlı klasör yapısını otomatik oluşturur.
 */
class StorageService
{
    private RcloneService $rclone;
    private string $basePath = 'YOUTHLEARN';

    // İzin verilen dosya kategorileri
    private const COMPANY_CATEGORIES = ['logos', 'covers', 'culture', 'jobs', 'events', 'documents', 'speakers', 'awards', 'gallery'];
    private const CANDIDATE_CATEGORIES = ['resumes', 'certificates', 'portfolios', 'avatars'];


    // Maksimum dosya boyutu: 2 GB (2048 MB)
    // Mimar Notu: PHP upload_max_filesize ve post_max_size ini de ayarlanmalı.
    private const MAX_FILE_SIZE = 2048 * 1024 * 1024;

    public function __construct()
    {
        $this->rclone = new RcloneService();
    }

    /**
     * Şirket dosyası yükler
     * 
     * @param string $companySlug Şirket slug'ı
     * @param string $category Kategori (logos, covers, jobs, events)
     * @param array $file $_FILES array elemanı
     * @param bool $async Asenkron yükleme (default: false)
     * @return array ['success' => bool, 'cdn_url' => string, 'job_id' => string, 'group_id' => string, 'error' => string]
     */
    public function uploadCompanyFile(string $companySlug, string $category, array $file, bool $async = false): array
    {
        // 1. Kategori doğrulama
        if (!in_array($category, self::COMPANY_CATEGORIES)) {
            return ['success' => false, 'error' => 'Geçersiz kategori: ' . $category];
        }

        // 2. Dosya doğrulama
        $validation = $this->validateFile($file, $category);
        if (!$validation['valid']) {
            return ['success' => false, 'error' => $validation['error']];
        }

        // 3. Güvenli dosya adı oluştur
        $safeFileName = $this->generateSafeFileName($file['name']);

        // 4. Uzak yol: YOUTHLEARN/companies/{slug}/{category}/
        $remotePath = "{$this->basePath}/companies/{$companySlug}/{$category}";

        // CDN URL (Önceden hesapla)
        $fullRemotePath = rtrim($remotePath, '/') . '/' . $safeFileName;
        $cdnBaseUrl = $this->rclone->getCdnBaseUrl();
        $cdnUrl = rtrim($cdnBaseUrl, '/') . '/' . ltrim($fullRemotePath, '/');

        try {
            // Asenkron için grup ID oluştur
            $group = $async ? 'upload_' . uniqid() : null;

            $result = $this->rclone->uploadFile($file['tmp_name'], $remotePath, $safeFileName, $async, $group);

            if ($async && is_array($result)) {
                return [
                    'success' => true,
                    'job_id' => $result['job_id'],
                    'group_id' => $result['group_id'],
                    'file_name' => $safeFileName,
                    'cdn_url' => $cdnUrl, // İstemciye URL bilgisini önceden verelim
                    'status' => 'pending'
                ];
            }

            return ['success' => true, 'cdn_url' => $result, 'file_name' => $safeFileName];
        } catch (Exception $e) {
            Logger::error("[STORAGE] Şirket dosya yükleme hatası: " . $e->getMessage());
            return ['success' => false, 'error' => 'Dosya yüklenemedi: ' . $e->getMessage()];
        }
    }

    /**
     * Aday dosyası yükler
     * 
     * @param string $candidateId Aday ID
     * @param string $category Kategori (resumes, certificates)
     * @param array $file $_FILES array elemanı
     * @param string|null $customFileName (Opsiyonel) Uzantısız özel dosya adı (ör: avatar_uuid_tel)
     * @return array
     */
    public function uploadCandidateFile(string $candidateId, string $category, array $file, ?string $customFileName = null): array
    {
        // 1. Kategori doğrulama
        if (!in_array($category, self::CANDIDATE_CATEGORIES)) {
            return ['success' => false, 'error' => 'Geçersiz kategori: ' . $category];
        }

        // 2. Dosya doğrulama
        $validation = $this->validateFile($file, $category);
        if (!$validation['valid']) {
            return ['success' => false, 'error' => $validation['error']];
        }

        // 3. Güvenli dosya adı (Custom gönderilirse formata uygular, değilse random yapar)
        $safeFileName = $this->generateSafeFileName($file['name'], $customFileName);

        // 4. Uzak yol: YOUTHLEARN/candidates/{id}/{category}/
        $remotePath = "{$this->basePath}/candidates/{$candidateId}/{$category}";

        try {
            $cdnUrl = $this->rclone->uploadFile($file['tmp_name'], $remotePath, $safeFileName);
            return ['success' => true, 'cdn_url' => $cdnUrl, 'file_name' => $safeFileName];
        } catch (Exception $e) {
            Logger::error("[STORAGE] Aday dosya yükleme hatası: " . $e->getMessage());
            return ['success' => false, 'error' => 'Dosya yüklenemedi: ' . $e->getMessage()];
        }
    }

    /**
     * Şirket dosyalarını listeler
     * 
     * @param string $companySlug Şirket slug'ı
     * @param string|null $category Opsiyonel kategori filtresi
     * @return array
     */
    public function listCompanyFiles(string $companySlug, ?string $category = null): array
    {
        $path = "{$this->basePath}/companies/{$companySlug}";
        if ($category && in_array($category, self::COMPANY_CATEGORIES)) {
            $path .= "/{$category}";
        }

        try {
            $files = $this->rclone->listFiles($path);
            return ['success' => true, 'files' => $this->formatFileList($files, $path)];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage(), 'files' => []];
        }
    }

    /**
     * Dosya siler (CDN URL veya path ile)
     * 
     * @param string $filePathOrUrl Dosya yolu veya CDN URL
     * @return array
     */
    public function deleteFile(string $filePathOrUrl): array
    {
        // CDN URL ise path'e çevir
        $path = $this->cdnUrlToPath($filePathOrUrl);

        try {
            $result = $this->rclone->deleteFile($path);
            return ['success' => $result];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Transfer (Upload) durumunu sorgular
     * 
     * @param string $groupId
     * @param int|null $jobId
     * @return array
     */
    public function getTransferProgress(string $groupId, ?int $jobId = null): array
    {
        return $this->rclone->getTransferProgress($groupId, $jobId);
    }

    // Kategoriye özel MIME tipleri
    private const CATEGORY_MIME_TYPES = [
        'logos' => ['image/jpeg', 'image/png', 'image/webp'],
        'covers' => ['image/jpeg', 'image/png', 'image/webp'],
        'culture' => ['image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/quicktime', 'video/x-msvideo'],
        'jobs' => ['image/jpeg', 'image/png', 'image/webp', 'application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'events' => ['image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/quicktime', 'video/x-msvideo'],
        'speakers' => ['image/jpeg', 'image/png', 'image/webp'],
        'documents' => ['application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'image/jpeg', 'image/png', 'image/webp'],
        'resumes' => ['application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'certificates' => ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'],
        'portfolios' => ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'],
        'avatars' => ['image/jpeg', 'image/png', 'image/webp'],
        'awards' => ['image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/quicktime', 'video/x-msvideo'],
        'gallery' => ['image/jpeg', 'image/png', 'image/webp']
    ];

    // ... (Constants)

    /**
     * Dosya doğrulama
     */
    private function validateFile(array $file, string $category): array
    {
        // Upload hatası kontrolü
        if ($file['error'] !== UPLOAD_ERR_OK) {
            return ['valid' => false, 'error' => 'Dosya yükleme hatası: ' . $file['error']];
        }

        // Boyut kontrolü
        if ($file['size'] > self::MAX_FILE_SIZE) {
            return ['valid' => false, 'error' => 'Dosya çok büyük. Maksimum: 100MB'];
        }

        // MIME tipi kontrolü
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);

        // Kategoriye göre izin verilen tipleri al
        $allowedTypes = self::CATEGORY_MIME_TYPES[$category] ?? [];

        if (empty($allowedTypes)) {
            // Fallback: Eğer kategori tanımlı değilse genel kontrole veya hataya düş
            // Şimdilik allow all yapmıyoruz, kesinlikle tanımlı olmalı.
            return ['valid' => false, 'error' => 'Kategori için dosya tipi tanımı bulunamadı: ' . $category];
        }

        if (!in_array($mimeType, $allowedTypes)) {
            return ['valid' => false, 'error' => "Geçersiz dosya tipi ($mimeType). İzin verilenler: " . implode(', ', $allowedTypes)];
        }

        return ['valid' => true];
    }

    /**
     * Güvenli dosya adı oluşturur
     */
    private function generateSafeFileName(string $originalName, ?string $customPrefix = null): string
    {
        // Uzantıyı ayır
        $pathInfo = pathinfo($originalName);
        $extension = strtolower($pathInfo['extension'] ?? 'bin');

        if ($customPrefix) {
            return $customPrefix . '.' . $extension;
        }

        // Benzersiz isim oluştur (timestamp + random)
        $safeName = time() . '_' . bin2hex(random_bytes(4)) . '.' . $extension;

        return $safeName;
    }

    /**
     * CDN URL'ini path'e çevirir
     */
    private function cdnUrlToPath(string $urlOrPath): string
    {
        $cdnBaseUrl = $this->rclone->getCdnBaseUrl();

        // Zaten path ise
        if (strpos($urlOrPath, 'http') !== 0) {
            return $urlOrPath;
        }

        // URL'den path çıkar
        return str_replace($cdnBaseUrl . '/', '', $urlOrPath);
    }

    /**
     * Dosya listesini formatlar
     */
    private function formatFileList(array $files, string $basePath): array
    {
        $cdnBase = rtrim($this->rclone->getCdnBaseUrl(), '/');
        // BytePlus auth sign CDN_PRIMARY_KEY .env dosyasından çekilecek
        $cdnPrimaryKey = EnvLoader::get('CDN_PRIMARY_KEY', 'ee9906995cb450168aaa7a89a97b5ac3');

        return array_map(function ($file) use ($cdnBase, $basePath, $cdnPrimaryKey) {
            $path = ltrim($basePath . '/' . $file['Name'], '/');
            $cdn_url = rtrim($cdnBase, '/') . '/' . ltrim($path, '/');
            
            if ($file['IsDir']) {
                $cdn_url = null;
            } else {
                // Eğer dosya video ise A Type token ile imzala
                $ext = strtolower(pathinfo($file['Name'], PATHINFO_EXTENSION));
                if (in_array($ext, ['mp4', 'mov', 'webm'])) {
                    if (!empty($cdnPrimaryKey)) {
                        $authDomain = new CDNAuthDomain($cdnPrimaryKey);
                        $cdn_url = $authDomain->genTypeAUrl($cdn_url);
                    } else {
                        Logger::error("[STORAGE] Uyarı: CDN_PRIMARY_KEY env dosyasında bulunamadı. Video URL'si imzalanamadı.");
                    }
                }
            }

            return [
                'name' => $file['Name'],
                'size' => $file['Size'] ?? 0,
                'modified' => $file['ModTime'] ?? null,
                'is_dir' => $file['IsDir'] ?? false,
                'cdn_url' => $cdn_url
            ];
        }, $files);
    }
}
