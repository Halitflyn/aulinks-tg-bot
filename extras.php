<?php
/**
 * extras.php — Модуль підтримки додаткових/вибіркових розкладів (PHP 5.5+).
 * Формат розкладу ідентичний базовому schedule.json.
 */

/**
 * Отримати список налаштованих extra-розкладів з конфігу.
 *
 * @param array $config
 * @return array
 */
function ex_list($config) {
    if (!isset($config['extra_schedules']) || !is_array($config['extra_schedules'])) {
        return array();
    }
    return $config['extra_schedules'];
}

/**
 * Безпечно завантажити розклад із JSON файлу.
 *
 * @param string $path
 * @return array|null
 */
function ex_load_json($path) {
    if (!file_exists($path)) {
        return null;
    }
    $raw = @file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

/**
 * Об'єднати базовий розклад із додатковим без порушення структури.
 * Lessons поєднуються та сортуються за зростанням номера пари.
 *
 * @param array $baseSchedule
 * @param array $extraSchedule
 * @return array
 */
function ex_merge($baseSchedule, $extraSchedule) {
    if (!is_array($baseSchedule) || empty($baseSchedule['schedule'])) {
        return is_array($extraSchedule) ? $extraSchedule : $baseSchedule;
    }
    if (!is_array($extraSchedule) || empty($extraSchedule['schedule'])) {
        return $baseSchedule;
    }

    $result = $baseSchedule;
    $days = array('monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday');

    foreach ($days as $dayKey) {
        $baseLessons = isset($result['schedule'][$dayKey]['lessons']) && is_array($result['schedule'][$dayKey]['lessons'])
            ? $result['schedule'][$dayKey]['lessons']
            : array();

        $extraLessons = isset($extraSchedule['schedule'][$dayKey]['lessons']) && is_array($extraSchedule['schedule'][$dayKey]['lessons'])
            ? $extraSchedule['schedule'][$dayKey]['lessons']
            : array();

        if (empty($extraLessons)) {
            continue;
        }

        // Якщо в базовому розкладі дня ще немає назви, підставимо з extra
        if (!isset($result['schedule'][$dayKey])) {
            $name = isset($extraSchedule['schedule'][$dayKey]['name']) ? $extraSchedule['schedule'][$dayKey]['name'] : $dayKey;
            $result['schedule'][$dayKey] = array(
                'name' => $name,
                'lessons' => array()
            );
        }

        // Поєднуємо уроки
        $merged = array_merge($baseLessons, $extraLessons);

        // Сортування за номером пари (PHP 5.5 сумісне)
        usort($merged, function($a, $b) {
            $numA = isset($a['number']) ? (int)$a['number'] : 0;
            $numB = isset($b['number']) ? (int)$b['number'] : 0;
            if ($numA === $numB) {
                return 0;
            }
            return ($numA < $numB) ? -1 : 1;
        });

        $result['schedule'][$dayKey]['lessons'] = $merged;
    }

    return $result;
}

/**
 * Отримати розклад користувача з урахуванням увімкнених extras.
 * ЗА ЗАМОВЧУВАННЯМ: якщо вибору немає в prefs — extra ВИМКНЕНО (default off).
 *
 * @param array $config
 * @param array $base
 * @param array $userPrefs
 * @return array
 */
function ex_user_schedule($config, $base, $userPrefs) {
    if (!is_array($base)) {
        return $base;
    }

    $extras = ex_list($config);
    if (empty($extras)) {
        return $base;
    }

    $userExtras = (isset($userPrefs['extras']) && is_array($userPrefs['extras']))
        ? $userPrefs['extras']
        : array();

    $merged = $base;

    foreach ($extras as $key => $info) {
        // За замовчуванням вимкнено: підключаємо лише якщо true
        if (empty($userExtras[$key])) {
            continue;
        }

        if (empty($info['json_path'])) {
            continue;
        }

        $extraData = ex_load_json($info['json_path']);
        if ($extraData !== null) {
            $merged = ex_merge($merged, $extraData);
        }
    }

    return $merged;
}

/**
 * Оновити файли всіх extra_schedules через існуючі в боті функції парсера.
 * Не створює затримок чи дублювання компілятора.
 *
 * @param array $config
 * @param string $histDir
 * @return array Статуси перевірки по кожному extra
 */
function ex_refresh_all($config, $histDir) {
    $extras = ex_list($config);
    $report = array();

    if (empty($extras)) {
        return $report;
    }

    foreach ($extras as $key => $info) {
        $name = isset($info['name']) ? $info['name'] : $key;
        $url = isset($info['url']) ? trim((string)$info['url']) : '';
        $localHtml = isset($info['local_html']) ? $info['local_html'] : '';
        $jsonPath = isset($info['json_path']) ? $info['json_path'] : '';
        $group = isset($info['group']) ? $info['group'] : $name;

        if ($url === '' || $localHtml === '' || $jsonPath === '') {
            $report[$key] = array('status' => 'SKIPPED', 'name' => $name, 'msg' => 'Неповні шляхи/URL в config');
            continue;
        }

        // Використовуємо наявну в боті функцію порівняння
        $check = checkScheduleDifferenceDetailed($url, $localHtml);

        if ($check['status'] === 'CHANGED') {
            $upd = applyScheduleUpdate($check['remote_html'], $localHtml, $jsonPath, $group, $histDir);
            if (!empty($upd['ok'])) {
                $report[$key] = array(
                    'status' => 'CHANGED',
                    'name' => $name,
                    'diff' => $upd['diff_text'],
                    'msg' => 'Оновлено успішно'
                );
            } else {
                $report[$key] = array(
                    'status' => 'ERROR',
                    'name' => $name,
                    'msg' => 'Помилка запису: ' . (isset($upd['diff_text']) ? $upd['diff_text'] : 'невідомо')
                );
            }
        } elseif ($check['status'] === 'NO_CHANGE') {
            $report[$key] = array('status' => 'NO_CHANGE', 'name' => $name, 'msg' => 'Без змін');
        } else {
            $report[$key] = array(
                'status' => 'ERROR',
                'name' => $name,
                'msg' => isset($check['msg']) ? $check['msg'] : 'Помилка перевірки сайту'
            );
        }
    }

    return $report;
}