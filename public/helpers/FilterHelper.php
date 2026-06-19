<?php
// public/helpers/FilterHelper.php

class FilterHelper
{
    /**
     * Build WHERE clause and bindings for candidate filtering
     *
     * @param array $params $_GET parameters
     * @param string $appAlias Alias for applications table (default: 'a')
     * @param string $candAlias Alias for candidates table (default: 'c')
     * @param string $paramPrefix Optional placeholder prefix to avoid collisions
     * @return array ['where' => string, 'bindings' => array]
     */
    public static function buildFilters($params, $appAlias = 'a', $candAlias = 'c', $paramPrefix = '')
    {
        $where = [];
        $bindings = [];
        $paramPrefix = trim((string) $paramPrefix);
        $paramPrefix = ltrim($paramPrefix, ':');
        $paramPrefix = $paramPrefix !== '' ? $paramPrefix . '_' : '';

        // Search (q) — "Google-like" Multi-term Search
        // Query: "Zeynep Kab" -> (firstName LIKE %Zeynep% OR lastName LIKE %Zeynep% ...) AND (firstName LIKE %Kab% OR ...)
        if (!empty($params['q'])) {
            $qRaw = trim($params['q']);
            // Split by space, filter out empty strings
            $terms = array_filter(explode(' ', $qRaw), function ($t) {
                return mb_strlen(trim($t)) > 0;
            });

            if (!empty($terms)) {
                $termGroups = [];
                $termCounter = 0;

                foreach ($terms as $term) {
                    $term = trim($term);
                    $fieldPlaceholders = [
                        'first_name' => ":{$paramPrefix}search_t_{$termCounter}_first_name",
                        'last_name' => ":{$paramPrefix}search_t_{$termCounter}_last_name",
                        'email' => ":{$paramPrefix}search_t_{$termCounter}_email",
                        'university' => ":{$paramPrefix}search_t_{$termCounter}_university",
                        'department' => ":{$paramPrefix}search_t_{$termCounter}_department",
                        'phone' => ":{$paramPrefix}search_t_{$termCounter}_phone",
                    ];

                    // Each term must match AT LEAST ONE of these fields (OR logic inside term, AND logic between terms)
                    $termGroup = "("
                        . "{$candAlias}.first_name LIKE {$fieldPlaceholders['first_name']} "
                        . "OR {$candAlias}.last_name LIKE {$fieldPlaceholders['last_name']} "
                        . "OR {$candAlias}.email LIKE {$fieldPlaceholders['email']} "
                        . "OR {$candAlias}.university LIKE {$fieldPlaceholders['university']} "
                        . "OR {$candAlias}.department LIKE {$fieldPlaceholders['department']} "
                        . "OR {$candAlias}.phone LIKE {$fieldPlaceholders['phone']}"
                        . ")";

                    $termGroups[] = $termGroup;
                    foreach ($fieldPlaceholders as $placeholder) {
                        $bindings[$placeholder] = "%{$term}%";
                    }
                    $termCounter++;
                }

                // All terms must be satisfied (AND)
                if (!empty($termGroups)) {
                    $where[] = "(" . implode(' AND ', $termGroups) . ")";
                }
            }
        }

        // Pipeline ID — Tekli veya çoklu aşama filtresi (virgülle ayrılmış veya array)
        if (!empty($params['pipeline_id']) && $params['pipeline_id'] !== 'ALL') {
            $pids = is_array($params['pipeline_id']) ? $params['pipeline_id'] : explode(',', $params['pipeline_id']);
            $pidPlaceholders = [];
            foreach ($pids as $i => $pid) {
                $pid = trim($pid);
                if (empty($pid) || $pid === 'ALL')
                    continue;
                $key = ":{$paramPrefix}pid_{$i}";
                $pidPlaceholders[] = $key;
                $bindings[$key] = $pid;
            }
            if (!empty($pidPlaceholders)) {
                $where[] = "{$appAlias}.pipeline_id IN (" . implode(',', $pidPlaceholders) . ")";
            }
        }

        // Rating — Yıldız aralığı filtresi (ör: 2-3 arası)
        if (!empty($params['rating'])) {
            $ratingMinKey = ":{$paramPrefix}rating_min";
            $where[] = "{$appAlias}.rating >= {$ratingMinKey}";
            $bindings[$ratingMinKey] = (int) $params['rating'];
        }
        if (!empty($params['rating_max'])) {
            $ratingMaxKey = ":{$paramPrefix}rating_max";
            $where[] = "{$appAlias}.rating <= {$ratingMaxKey}";
            $bindings[$ratingMaxKey] = (int) $params['rating_max'];
        }

        // Date Range (created_at)
        if (!empty($params['date_min'])) {
            $dateMinKey = ":{$paramPrefix}date_min";
            $where[] = "{$appAlias}.created_at >= {$dateMinKey}";
            $bindings[$dateMinKey] = $params['date_min'] . ' 00:00:00';
        }
        if (!empty($params['date_max'])) {
            $dateMaxKey = ":{$paramPrefix}date_max";
            $where[] = "{$appAlias}.created_at <= {$dateMaxKey}";
            $bindings[$dateMaxKey] = $params['date_max'] . ' 23:59:59';
        }

        // Auto Score
        if (isset($params['score_min']) && $params['score_min'] !== '') {
            $scoreMinKey = ":{$paramPrefix}score_min";
            $where[] = "{$appAlias}.auto_score >= {$scoreMinKey}";
            $bindings[$scoreMinKey] = (int) $params['score_min'];
        }
        if (isset($params['score_max']) && $params['score_max'] !== '') {
            $scoreMaxKey = ":{$paramPrefix}score_max";
            $where[] = "{$appAlias}.auto_score <= {$scoreMaxKey}";
            $bindings[$scoreMaxKey] = (int) $params['score_max'];
        }

        // University (Array or String)
        if (!empty($params['university'])) {
            $unis = is_array($params['university']) ? $params['university'] : explode(',', $params['university']);
            $uPlaceholders = [];
            foreach ($unis as $i => $u) {
                if (empty($u))
                    continue;
                $key = ":{$paramPrefix}univ_{$i}";
                $uPlaceholders[] = $key;
                $bindings[$key] = $u;
            }
            if (!empty($uPlaceholders)) {
                $where[] = "{$candAlias}.university IN (" . implode(',', $uPlaceholders) . ")";
            }
        }

        // Department
        if (!empty($params['department'])) {
            $depts = is_array($params['department']) ? $params['department'] : explode(',', $params['department']);
            $dPlaceholders = [];
            foreach ($depts as $i => $d) {
                if (empty($d))
                    continue;
                $key = ":{$paramPrefix}dept_{$i}";
                $dPlaceholders[] = $key;
                $bindings[$key] = $d;
            }
            if (!empty($dPlaceholders)) {
                $where[] = "{$candAlias}.department IN (" . implode(',', $dPlaceholders) . ")";
            }
        }

        // Grade / Degree
        if (!empty($params['grade'])) {
            $grades = is_array($params['grade']) ? $params['grade'] : explode(',', $params['grade']);
            $gPlaceholders = [];
            foreach ($grades as $i => $g) {
                $g = trim((string) $g);
                if ($g === '') {
                    continue;
                }
                $key = ":{$paramPrefix}grade_{$i}";
                $gPlaceholders[] = $key;
                $bindings[$key] = $g;
            }
            if (!empty($gPlaceholders)) {
                $where[] = "TRIM({$candAlias}.grade) IN (" . implode(',', $gPlaceholders) . ")";
            }
        }

        // Graduation Year
        if (!empty($params['grad_year_min'])) {
            $gradMinKey = ":{$paramPrefix}grad_min";
            $where[] = "{$candAlias}.graduation_year >= {$gradMinKey}";
            $bindings[$gradMinKey] = (int) $params['grad_year_min'];
        }
        if (!empty($params['grad_year_max'])) {
            $gradMaxKey = ":{$paramPrefix}grad_max";
            $where[] = "{$candAlias}.graduation_year <= {$gradMaxKey}";
            $bindings[$gradMaxKey] = (int) $params['grad_year_max'];
        }

        // Gender
        if (!empty($params['gender'])) {
            $genderKey = ":{$paramPrefix}gender";
            $where[] = "{$candAlias}.gender = {$genderKey}";
            $bindings[$genderKey] = $params['gender'];
        }


        // Favorite Status (Tri-State)
        if (!empty($params['favorite_status'])) {
            if ($params['favorite_status'] === 'fav') {
                $where[] = "{$appAlias}.is_favorite = 1";
            } elseif ($params['favorite_status'] === 'non_fav') {
                $where[] = "{$appAlias}.is_favorite = 0";
            }
        }
        // Backward compatibility
        elseif (!empty($params['only_favorites']) && filter_var($params['only_favorites'], FILTER_VALIDATE_BOOLEAN)) {
            $where[] = "{$appAlias}.is_favorite = 1";
        }

        return ['where' => implode(' AND ', $where), 'bindings' => $bindings];
    }
}
