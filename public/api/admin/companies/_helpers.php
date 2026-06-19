<?php

if (!defined('YOUTHLEARN_ADMIN_COMPANY_HELPERS')) {
    define('YOUTHLEARN_ADMIN_COMPANY_HELPERS', true);

    function adminCompaniesOptionalString(array $input, string $key): ?string
    {
        if (!array_key_exists($key, $input)) {
            return null;
        }

        $value = trim((string) $input[$key]);
        return $value === '' ? null : $value;
    }

    function adminCompaniesEmployeeRanges(): array
    {
        return [
            '0-1',
            '1-10',
            '2-10',
            '11-50',
            '51-200',
            '201-500',
            '501-1.000',
            '501-1000',
            '1.001-5.000',
            '5.001-10.000',
            '1000+',
            '10.000+',
        ];
    }

    function adminCompaniesBindValue(PDOStatement $stmt, string $placeholder, $value): void
    {
        if ($value === null) {
            $stmt->bindValue($placeholder, null, PDO::PARAM_NULL);
            return;
        }

        $stmt->bindValue($placeholder, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }

    function adminCompaniesValidatePayload(array $input, bool $requireName): array
    {
        $payload = [];

        if ($requireName || array_key_exists('name', $input)) {
            $name = trim((string) ($input['name'] ?? ''));

            if ($name === '' || mb_strlen($name, 'UTF-8') < 2) {
                Response::error('Şirket adı zorunludur.', 422);
            }

            if (mb_strlen($name, 'UTF-8') > 255) {
                Response::error('Şirket adı en fazla 255 karakter olabilir.', 422);
            }

            $payload['name'] = $name;
        }

        $stringFields = [
            'logoUrl' => 'logo_url',
            'coverImageUrl' => 'cover_image_url',
            'website' => 'website',
            'sector' => 'sector',
            'employeeCount' => 'employee_count_range',
            'about' => 'about',
            'address' => 'address',
            'addressIframe' => 'address_iframe',
        ];

        foreach ($stringFields as $inputKey => $dbKey) {
            if (array_key_exists($inputKey, $input)) {
                $payload[$dbKey] = adminCompaniesOptionalString($input, $inputKey);
            }
        }

        if (isset($payload['employee_count_range']) && $payload['employee_count_range'] !== null) {
            if (!in_array($payload['employee_count_range'], adminCompaniesEmployeeRanges(), true)) {
                Response::error('Geçersiz çalışan sayısı aralığı.', 422);
            }
        }

        if (isset($payload['address'])) {
            $payload['address'] = $payload['address'] === null ? null : strip_tags($payload['address']);
        }

        if (isset($payload['address_iframe']) && $payload['address_iframe'] !== null) {
            $iframe = trim($payload['address_iframe']);
            if (strpos($iframe, '<iframe') !== 0 || !preg_match('/google\.com\/maps/', $iframe)) {
                Response::error('Geçersiz iframe kodu sağlandı. Sadece Google Maps Embed kodu kabul edilir.', 422);
            }
            $payload['address_iframe'] = $iframe;
        }

        if (array_key_exists('status', $input)) {
            $status = trim((string) $input['status']);

            if (!in_array($status, ['active', 'inactive'], true)) {
                Response::error('Geçersiz şirket durumu.', 422);
            }

            $payload['is_verified'] = $status === 'active' ? 1 : 0;
        }

        // Hesap türü: kurumsal firma (company) veya üniversite kulübü (club).
        if (array_key_exists('type', $input)) {
            $type = trim((string) $input['type']);
            if (!in_array($type, ['company', 'club'], true)) {
                Response::error('Geçersiz hesap türü. (company | club)', 422);
            }
            $payload['type'] = $type;
        }

        // Kulübe özel alan: üniversite ARTIK FK (ref_universities.id). Metin değil.
        // club_profiles.university_id'ye yazılır.
        if (array_key_exists('university_id', $input)) {
            $uniId = $input['university_id'];
            if ($uniId === null || $uniId === '') {
                $payload['university_id'] = null;
            } else {
                $uniId = (int) $uniId;
                if ($uniId <= 0) {
                    Response::error('Geçersiz üniversite seçimi.', 422);
                }
                $payload['university_id'] = $uniId;
            }
        }

        if (array_key_exists('socials', $input)) {
            $socials = $input['socials'];

            if (is_string($socials)) {
                $decodedSocials = json_decode($socials, true);
                if ($socials !== '' && json_last_error() !== JSON_ERROR_NONE) {
                    Response::error('Sosyal medya bağlantıları geçersiz JSON formatında.', 422);
                }
                $socials = $decodedSocials ?: [];
            }

            if (!is_array($socials)) {
                Response::error('Sosyal medya bağlantıları geçersiz formatta.', 422);
            }

            $allowedPlatforms = ['linkedin', 'twitter', 'facebook', 'instagram'];
            $normalizedSocials = [];

            foreach ($socials as $social) {
                if (!is_array($social)) {
                    continue;
                }

                $platform = trim((string) ($social['platform'] ?? ''));
                $url = trim((string) ($social['url'] ?? ''));

                if ($platform === '' || $url === '') {
                    continue;
                }

                if (!in_array($platform, $allowedPlatforms, true)) {
                    Response::error('Geçersiz sosyal medya platformu.', 422);
                }

                $normalizedSocials[] = [
                    'platform' => $platform,
                    'url' => $url,
                ];
            }

            $payload['socials'] = json_encode($normalizedSocials, JSON_UNESCAPED_UNICODE);
        }

        return $payload;
    }

    function adminCompaniesFetch(PDO $db, string $companyId): ?array
    {
        $stmt = $db->prepare("
            SELECT
                c.id,
                c.name,
                c.slug,
                c.logo_url AS logoUrl,
                c.cover_image_url AS coverImageUrl,
                c.website,
                COALESCE(c.sector, '-') AS sector,
                COALESCE(c.employee_count_range, '-') AS employeeCount,
                c.about,
                c.address,
                c.address_iframe AS addressIframe,
                c.socials,
                c.type,
                cp.university_id AS university_id,
                ru.name AS university,
                CASE WHEN c.is_verified = 1 THEN 'active' ELSE 'inactive' END AS status,
                c.created_at AS createdAt,
                c.updated_at AS updatedAt,
                COALESCE((
                    SELECT COUNT(*)
                    FROM jobs j
                    WHERE j.company_id = c.id AND j.status = 'YAYINDA'
                ), 0) AS activeJobCount,
                COALESCE((
                    SELECT COUNT(*)
                    FROM events e
                    WHERE e.company_id = c.id AND e.status = 'YAYINDA'
                ), 0) AS activeEventCount,
                COALESCE((
                    SELECT COUNT(*)
                    FROM applications a
                    INNER JOIN jobs j ON j.id = a.job_id
                    WHERE j.company_id = c.id
                ), 0) AS jobApplicationCount,
                COALESCE((
                    SELECT COUNT(*)
                    FROM event_registrations er
                    INNER JOIN events e ON e.id = er.event_id
                    WHERE e.company_id = c.id AND er.status != 'IPTAL'
                ), 0) AS eventRegistrationCount,
                (
                    COALESCE((
                        SELECT COUNT(*)
                        FROM applications a
                        INNER JOIN jobs j ON j.id = a.job_id
                        WHERE j.company_id = c.id
                    ), 0)
                    +
                    COALESCE((
                        SELECT COUNT(*)
                        FROM event_registrations er
                        INNER JOIN events e ON e.id = er.event_id
                        WHERE e.company_id = c.id AND er.status != 'IPTAL'
                    ), 0)
                ) AS totalApplications
            FROM companies c
            LEFT JOIN club_profiles cp ON cp.company_id = c.id
            LEFT JOIN ref_universities ru ON ru.id = cp.university_id
            WHERE c.id = :id
            LIMIT 1
        ");
        $stmt->bindValue(':id', $companyId);
        $stmt->execute();

        $company = $stmt->fetch(PDO::FETCH_ASSOC);
        return $company ?: null;
    }

    function adminCompaniesFetchByIdentifier(PDO $db, string $identifier): ?array
    {
        $stmt = $db->prepare('SELECT id FROM companies WHERE id = :id OR slug = :slug LIMIT 1');
        $stmt->bindValue(':id', $identifier);
        $stmt->bindValue(':slug', $identifier);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || empty($row['id'])) {
            return null;
        }

        return adminCompaniesFetch($db, (string) $row['id']);
    }
}
