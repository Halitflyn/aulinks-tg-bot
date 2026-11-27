<?php
/**
 * bot.php — фінальна зібрана версія для основного бота ІВ-22 з підтримкою extra_schedules.
 * База: оригінальна стабільна логіка бота + безпечний модуль extras.php (PHP 5.5+).
 */

date_default_timezone_set('Europe/Kiev');
ini_set('memory_limit', '64M');
set_time_limit(0);
ignore_user_abort(true);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/bot_error.log');
ini_set('default_socket_timeout', 12);

$bot_start_ts = time();

// ============================================================
// ЗАХИСТ ВІД ДУБЛІКАТІВ (LOCK FILE)
// ============================================================
$lock_file = __DIR__ . '/bot.lock';
$lock_fp = @fopen($lock_file, 'c+');
if (!$lock_fp || !@flock($lock_fp, LOCK_EX | LOCK_NB)) {
    // Якщо інший процес уже тримає файл — цей процес ТИХО і спокійно закривається
    exit(0);
}

require_once __DIR__ . '/extras.php';

// ============================================================
// 1. КОНФІГУРАЦІЯ ТА КЛЮЧІ
// ============================================================
$config_file = __DIR__ . '/config.json';
if (!file_exists($config_file)) {
    die("Помилка: Не знайдено файл config.json");
}

$config = json_decode(file_get_contents($config_file), true);
if (!is_array($config)) {
    die("Помилка: config.json містить некоректний JSON");
}

// Завантаження секретів із keys.json
$keys_file = __DIR__ . '/keys.json';
$keys = array();
if (file_exists($keys_file)) {
    $tmp_keys = json_decode(file_get_contents($keys_file), true);
    if (is_array($tmp_keys)) {
        $keys = $tmp_keys;
    }
}

// Пріоритет: keys.json -> config.json
$token = isset($keys['token']) && trim((string)$keys['token']) !== ''
    ? trim((string)$keys['token'])
    : (isset($config['token']) ? trim((string)$config['token']) : '');

$admin_id = isset($keys['admin_id']) && trim((string)$keys['admin_id']) !== ''
    ? (string)$keys['admin_id']
    : (isset($config['admin_id']) ? (string)$config['admin_id'] : '');

$github_token = isset($keys['github_token']) && trim((string)$keys['github_token']) !== ''
    ? trim((string)$keys['github_token'])
    : (isset($config['github_token']) ? trim((string)$config['github_token']) : '');

// Прокидаємо github_token у $config, щоб функції GitHub sync його бачили
if ($github_token !== '') {
    $config['github_token'] = $github_token;
}

$bot_port = isset($config['port']) ? (int)$config['port'] : 8081;

if ($token === '' || $admin_id === '') {
    die("Помилка: у keys.json (або config.json) не задано token або admin_id");
}

$url = "https://api.telegram.org/bot{$token}/";

$users_file = isset($config['paths']['users_file']) ? $config['paths']['users_file'] : __DIR__ . '/users.txt';
$prefs_file = isset($config['paths']['prefs_file']) ? $config['paths']['prefs_file'] : __DIR__ . '/prefs.json';
$state_file = isset($config['paths']['state_file']) ? $config['paths']['state_file'] : __DIR__ . '/state.json';
$hw_file    = isset($config['paths']['hw_file']) ? $config['paths']['hw_file'] : __DIR__ . '/homework.json';
$json_path  = isset($config['paths']['json_path']) ? $config['paths']['json_path'] : __DIR__ . '/schedule.json';

$local_html_path = isset($config['paths']['local_html'])
    ? $config['paths']['local_html']
    : (is_dir('/sdcard/pws/www/Aulinks-main')
        ? '/sdcard/pws/www/Aulinks-main/IV-22z.html'
        : dirname(dirname(dirname(__DIR__))) . '/Aulinks-main/IV-22z.html');

$lpnu_schedule_url = isset($config['urls']['schedule_url'])
    ? trim((string)$config['urls']['schedule_url'])
    : "https://student.lpnu.ua/students_schedule?studygroup_abbrname=%D0%86%D0%92-22&semestr=1&semestrduration=1";

$github_owner = isset($config['github_owner']) ? trim((string)$config['github_owner']) : 'Halitflyn';
$target_repo  = (strpos(str_replace('\\', '/', __FILE__), '/test/') !== false || $bot_port === 8082) ? 'AulinksTest' : 'Aulinks';
$web_app_url  = isset($config['urls']['web_app_url']) ? $config['urls']['web_app_url'] : ('https://' . strtolower($github_owner) . '.github.io/' . $target_repo . '/');
$hw_app_url   = isset($config['urls']['hw_app_url']) ? $config['urls']['hw_app_url'] : $web_app_url;

$AULINKS_HIST_DIR = isset($config['paths']['history_dir'])
    ? $config['paths']['history_dir']
    : __DIR__ . '/history';

$group_name = isset($config['schedule_group']) ? trim((string)$config['schedule_group']) : 'ІВ-22';

// ============================================================
// 2. СТАН / КЕШІ
// ============================================================
$last_update = 0;
$last_notif_check = 0;
$anti_spam = array();

// Автоматичний шпигун: Пн–Пт 05:30–06:00, Нд 20:30–21:00.
$auto_check_date = '';
$auto_check_target_ts = 0;
$last_global_check = 0;
$user_check_cooldowns = array();

$cache_schedule = null; $time_schedule = 0;
$cache_prefs    = array(); $time_prefs = 0;
$cache_state    = array(); $time_state = 0;
$cache_hw       = '[]'; $time_hw = 0;

$ctx = stream_context_create(array(
    'http' => array(
        'timeout' => 15,
        'ignore_errors' => true
    ),
    'ssl' => array(
        'verify_peer' => false,
        'verify_peer_name' => false
    )
));

// ============================================================
// 3. СЛУЖБОВІ ФУНКЦІЇ
// ============================================================
function ensureParentDir($file_path) {
    $dir = dirname($file_path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
}

function jsonWrite($file_path, $data) {
    ensureParentDir($file_path);
    return @file_put_contents(
        $file_path,
        json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
        LOCK_EX
    );
}

function escapeHtml($str) {
    return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
}

function apiRequest($method, $data, $url, $ctx) {
    $options = array(
        'http' => array(
            'header'  => "Content-Type: application/json\r\n",
            'method'  => 'POST',
            'content' => json_encode($data, JSON_UNESCAPED_UNICODE),
            'timeout' => 15,
            'ignore_errors' => true
        ),
        'ssl' => array(
            'verify_peer' => false,
            'verify_peer_name' => false
        )
    );
    return @file_get_contents($url . $method, false, stream_context_create($options));
}

function sendMessage($chat_id, $text, $keyboard = null, $url, $ctx) {
    $data = array(
        'chat_id' => $chat_id,
        'text' => $text,
        'parse_mode' => 'HTML',
        'disable_web_page_preview' => true
    );
    if ($keyboard !== null) {
        $data['reply_markup'] = $keyboard;
    }
    apiRequest('sendMessage', $data, $url, $ctx);
}

function editMessage($chat_id, $msg_id, $text, $keyboard, $url, $ctx) {
    $data = array(
        'chat_id' => $chat_id,
        'message_id' => $msg_id,
        'text' => $text,
        'parse_mode' => 'HTML',
        'disable_web_page_preview' => true
    );
    if ($keyboard !== null) {
        $data['reply_markup'] = $keyboard;
    }
    apiRequest('editMessageText', $data, $url, $ctx);
}

function answerCallback($cb_id, $text, $url, $ctx) {
    apiRequest('answerCallbackQuery', array(
        'callback_query_id' => $cb_id,
        'text' => $text,
        'show_alert' => false
    ), $url, $ctx);
}

function broadcastWithThrottling($users_file, $text, $url, $ctx, $exclude_id = 0) {
    global $prefs;

    if (!file_exists($users_file)) return;

    $raw = @file_get_contents($users_file);
    if ($raw === false) return;

    $all_users = array_unique(array_filter(explode("\n", str_replace("\r", '', $raw))));

    $textLower = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);

    $isChangeNotice =
        strpos($textLower, 'оновлено розклад') !== false ||
        strpos($textLower, 'оновлено розклад занять') !== false ||
        strpos($textLower, 'розклад оновлено') !== false ||
        strpos($textLower, 'на сайті політеху оновився розклад') !== false;

    foreach ($all_users as $uid) {
        $uid = trim($uid);

        if ($uid === '' || (string)$uid === (string)$exclude_id) {
            continue;
        }

        if ($isChangeNotice && isset($prefs[$uid]['n_changes']) && !$prefs[$uid]['n_changes']) {
            continue;
        }

        sendMessage($uid, $text, null, $url, $ctx);
        usleep(200000);
    }
}

// ============================================================
// 4. КЛАВІАТУРА
// ============================================================
function getBotMainKeyboard($is_admin = false) {
    $rows = array(
        array(
            array('text' => '📅 Сьогодні'),
            array('text' => '🗓 Завтра'),
            array('text' => '⏭ Наст. тиждень')
        ),
        array(
            array('text' => '📚 All'),
            array('text' => '❓ Help'),
            array('text' => '⚙️ Налаштування')
        )
    );

    if ($is_admin) {
        $rows[] = array(
            array('text' => '🛠 Оновити сайт')
        );
    }

    return array(
        'keyboard' => $rows,
        'resize_keyboard' => true,
        'is_persistent' => false
    );
}

function getWebScheduleKeyboard($web_app_url) {
    return array(
        'inline_keyboard' => array(
            array(
                array(
                    'text' => '🌐 Відкрити веб-розклад',
                    'web_app' => array('url' => $web_app_url)
                )
            )
        )
    );
}

// ============================================================
// 5. НАЛАШТУВАННЯ
// ============================================================
function getSettingsKeyboard($chat_id, $prefs, $menu = 'main', $config = array()) {
    $user_sub = isset($prefs[$chat_id]['subgroup']) ? $prefs[$chat_id]['subgroup'] : 'all';
    $n_daily = isset($prefs[$chat_id]['n_daily']) ? (bool)$prefs[$chat_id]['n_daily'] : false;
    $n_changes = isset($prefs[$chat_id]['n_changes']) ? (bool)$prefs[$chat_id]['n_changes'] : true;

    if ($menu === 'main') {
        $rows = array(
            array(
                array('text' => ($user_sub === 'sub1' ? '✅ ' : '') . '1-ша підгр.', 'callback_data' => 'set_sub1'),
                array('text' => ($user_sub === 'sub2' ? '✅ ' : '') . '2-га підгр.', 'callback_data' => 'set_sub2'),
                array('text' => ($user_sub === 'all' ? '✅ ' : '') . 'Всі', 'callback_data' => 'set_all')
            ),
            array(
                array('text' => '🔔 Сповіщення', 'callback_data' => 'menu_notif')
            )
        );

        $extras = ex_list($config);
        if (!empty($extras)) {
            $rows[] = array(
                array('text' => '📑 Додаткові розклади', 'callback_data' => 'menu_extras')
            );
        }

        return array('inline_keyboard' => $rows);
    }

    if ($menu === 'extras') {
        $extras = ex_list($config);
        $userExtras = (isset($prefs[$chat_id]['extras']) && is_array($prefs[$chat_id]['extras']))
            ? $prefs[$chat_id]['extras']
            : array();

        $rows = array();
        foreach ($extras as $key => $info) {
            $isOn = !empty($userExtras[$key]);
            $title = ($isOn ? '✅ ' : '❌ ') . (isset($info['name']) ? $info['name'] : $key);
            $rows[] = array(
                array('text' => $title, 'callback_data' => 'ex_toggle_' . $key)
            );
        }
        $rows[] = array(
            array('text' => '🔙 Назад', 'callback_data' => 'menu_main')
        );
        return array('inline_keyboard' => $rows);
    }

    return array(
        'inline_keyboard' => array(
            array(
                array(
                    'text' => '🔔 Зміни розкладу: ' . ($n_changes ? '✅ Увімкнено' : '❌ Вимкнено'),
                    'callback_data' => 'toggle_changes'
                )
            ),
            array(
                array(
                    'text' => '🕔 Щоденний розклад (17:00): ' . ($n_daily ? '✅ Увімкнено' : '❌ Вимкнено'),
                    'callback_data' => 'toggle_daily'
                )
            ),
            array(
                array('text' => '🔙 Назад', 'callback_data' => 'menu_main')
            )
        )
    );
}

// ============================================================
// 6. КОМПІЛЯТОР РОЗКЛАДУ
// ============================================================
function parseTeacherAndRoom($line, $fixTypos = true) {
    $clean = trim(preg_replace('/\s+/u', ' ', str_replace("\xc2\xa0", ' ', (string)$line)));
    $parts = array_values(array_filter(array_map('trim', explode(',', $clean))));

    $teacher = '';
    $room = '';
    $type = 'lecture';

    $detectType = function($s) {
        $s = mb_strtolower((string)$s, 'UTF-8');
        if (mb_strpos($s, 'лек') !== false) return 'lecture';
        if (mb_strpos($s, 'практ') !== false || mb_strpos($s, 'семін') !== false) return 'practical';
        if (mb_strpos($s, 'лаб') !== false) return 'lab';
        return 'lecture';
    };

    if (count($parts) >= 3) {
        $teacher = $parts[0];
        $room = $parts[1];
        $type = $detectType($parts[2]);
    } elseif (count($parts) === 2) {
        $type = $detectType($parts[1]);
        $combo = $parts[0];
        if (preg_match('/^([^\d]+?)\s*(\d+.*)$/u', $combo, $m)) {
            $teacher = trim($m[1]);
            $room = trim($m[2]);
        } else {
            $teacher = $combo;
        }
    } elseif (count($parts) === 1) {
        $combo = $parts[0];
        if (preg_match('/^([^\d]+?)\s*(\d+.*)$/u', $combo, $m)) {
            $teacher = trim($m[1]);
            $room = trim($m[2]);
        } else {
            $teacher = $combo;
        }
    }

    if ($fixTypos) {
        $tLow = mb_strtolower($teacher, 'UTF-8');
        if (mb_strpos($tLow, 'редзіняк') !== false || mb_strpos($tLow, 'рендзіняк') !== false) {
            $teacher = 'Рендзіняк С.Й.';
        }
        // Маніпуляції з аудиторіями повністю прибрано:
        // аудиторія та корпус завжди беруться в точності з офіційного сайту LPNU.
    }

    return array('teacher' => $teacher, 'room' => $room, 'type' => $type);
}

function compileLpnuHtmlToJson($html, $group = 'ІВ-22', $startDate = '2026-09-01', $fixTypos = true) {
    $times = array(
        1 => '08:30 – 09:50',
        2 => '10:05 – 11:25',
        3 => '11:40 – 13:00',
        4 => '13:15 – 14:35',
        5 => '14:50 – 16:10',
        6 => '16:25 – 17:45',
        7 => '18:00 – 19:20',
        8 => '19:30 – 20:50'
    );

    $daysMap = array(
        'пн' => 'monday', 'понеділок' => 'monday',
        'вт' => 'tuesday', 'вівторок' => 'tuesday',
        'ср' => 'wednesday', 'середа' => 'wednesday',
        'чт' => 'thursday', 'четвер' => 'thursday',
        'пт' => 'friday', 'п\'ятниця' => 'friday', 'п’ятниця' => 'friday',
        'сб' => 'saturday', 'субота' => 'saturday'
    );

    $schedule = array(
        'monday'    => array('name' => 'Понеділок', 'lessons' => array()),
        'tuesday'   => array('name' => 'Вівторок', 'lessons' => array()),
        'wednesday' => array('name' => 'Середа', 'lessons' => array()),
        'thursday'  => array('name' => 'Четвер', 'lessons' => array()),
        'friday'    => array('name' => 'П’ятниця', 'lessons' => array())
    );

    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    if (!@$dom->loadHTML(mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8'))) {
        libxml_clear_errors();
        return array('group' => $group, 'startDate' => $startDate, 'schedule' => $schedule);
    }
    libxml_clear_errors();
    $xpath = new DOMXPath($dom);

    $headers = $xpath->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' view-grouping-header ')]");

    foreach ($headers as $header) {
        $dayRaw = mb_strtolower(trim($header->textContent), 'UTF-8');
        if (!isset($daysMap[$dayRaw])) continue;
        $dayKey = $daysMap[$dayRaw];

        $curr = $header->nextSibling;
        $currLessonNum = null;

        while ($curr) {
            if ($curr->nodeType === XML_ELEMENT_NODE) {
                $class = $curr->getAttribute('class');
                if (strpos($class, 'view-grouping-header') !== false) break;

                if ($curr->nodeName === 'h3') {
                    $currLessonNum = (int)trim($curr->textContent);
                } elseif (strpos($class, 'stud_schedule') !== false && $currLessonNum !== null) {
                    $rowNodes = $xpath->query(".//div[contains(concat(' ', normalize-space(@class), ' '), ' views-row ')]", $curr);
                    $rowDataList = array();

                    foreach ($rowNodes as $row) {
                        $contentNodes = $xpath->query(".//*[contains(concat(' ', normalize-space(@class), ' '), ' group_content ')]", $row);
                        if ($contentNodes->length === 0) continue;

                        $contentElem = $contentNodes->item(0);
                        $parent = $contentElem->parentNode;
                        $parentId = $parent ? mb_strtolower($parent->getAttribute('id'), 'UTF-8') : '';

                        $weeks = 'all';
                        $subgroup = 'all';

                        if (strpos($parentId, 'chys') !== false) {
                            $weeks = 'num';
                        } elseif (strpos($parentId, 'znam') !== false) {
                            $weeks = 'den';
                        } elseif (strpos($parentId, 'full') !== false) {
                            $weeks = 'all';
                        }

                        if (strpos($parentId, 'sub_1') !== false || strpos($parentId, 'sub1') !== false) {
                            $subgroup = 'sub1';
                        } elseif (strpos($parentId, 'sub_2') !== false || strpos($parentId, 'sub2') !== false) {
                            $subgroup = 'sub2';
                        }

                        $lines = array();
                        $currentLine = '';
                        foreach ($contentElem->childNodes as $child) {
                            if ($child->nodeType === XML_TEXT_NODE) {
                                $currentLine .= ' ' . $child->nodeValue;
                            } elseif ($child->nodeName === 'br') {
                                $t = trim(preg_replace('/\s+/u', ' ', str_replace("\xc2\xa0", ' ', $currentLine)));
                                if ($t !== '') $lines[] = $t;
                                $currentLine = '';
                            } else {
                                $currentLine .= ' ' . $child->textContent;
                            }
                        }

                        $t = trim(preg_replace('/\s+/u', ' ', str_replace("\xc2\xa0", ' ', $currentLine)));
                        if ($t !== '') $lines[] = $t;

                        $subject = !empty($lines[0]) ? $lines[0] : '';
                        $metaLine = implode(', ', array_slice($lines, 1));
                        $meta = parseTeacherAndRoom($metaLine, $fixTypos);

                        if ($subject !== '') {
                            $rowDataList[] = array(
                                'subject' => $subject,
                                'type' => $meta['type'],
                                'teacher' => $meta['teacher'],
                                'room' => $meta['room'],
                                'weeks' => $weeks,
                                'group' => $subgroup
                            );
                        }
                    }

                    if (!empty($rowDataList)) {
                        $pairTime = isset($times[$currLessonNum]) ? $times[$currLessonNum] : '08:30 – 09:50';

                        if (count($rowDataList) === 1 && $rowDataList[0]['weeks'] === 'all' && $rowDataList[0]['group'] === 'all') {
                            $item = $rowDataList[0];
                            $schedule[$dayKey]['lessons'][] = array(
                                'number' => $currLessonNum,
                                'time' => $pairTime,
                                'subject' => $item['subject'],
                                'type' => $item['type'],
                                'teacher' => $item['teacher'],
                                'room' => $item['room'],
                                'weeks' => 'all',
                                'subgroups' => array()
                            );
                        } else {
                            $subItems = array();
                            foreach ($rowDataList as $r) {
                                $subItems[] = array(
                                    'group' => $r['group'],
                                    'weeks' => $r['weeks'],
                                    'subject' => $r['subject'],
                                    'type' => $r['type'],
                                    'teacher' => $r['teacher'],
                                    'room' => $r['room']
                                );
                            }

                            $schedule[$dayKey]['lessons'][] = array(
                                'number' => $currLessonNum,
                                'time' => $pairTime,
                                'subject' => '',
                                'type' => 'mixed',
                                'teacher' => '',
                                'room' => '',
                                'weeks' => 'all',
                                'subgroups' => $subItems
                            );
                        }
                    }
                }
            }
            $curr = $curr->nextSibling;
        }

        usort($schedule[$dayKey]['lessons'], function($a, $b) {
            return $a['number'] - $b['number'];
        });
    }

    return array(
        'group' => $group,
        'startDate' => $startDate,
        'schedule' => $schedule
    );
}

function normalizeLessonForDiff($lesson) {
    if (!empty($lesson['subgroups'])) {
        $parts = array();
        foreach ($lesson['subgroups'] as $s) {
            $parts[] = sprintf(
                '%s%s — %s — %s — %s',
                isset($s['weeks']) && $s['weeks'] === 'num' ? '[Чис] ' : (isset($s['weeks']) && $s['weeks'] === 'den' ? '[Знам] ' : ''),
                isset($s['subject']) ? $s['subject'] : '',
                isset($s['teacher']) ? $s['teacher'] : '',
                isset($s['room']) && $s['room'] !== '' ? $s['room'] : 'ауд.?',
                isset($s['type']) ? $s['type'] : ''
            );
        }
        return implode(' / ', $parts);
    }

    return sprintf(
        '%s — %s — %s — %s',
        isset($lesson['subject']) ? $lesson['subject'] : '',
        isset($lesson['teacher']) ? $lesson['teacher'] : '',
        isset($lesson['room']) && $lesson['room'] !== '' ? $lesson['room'] : 'ауд.?',
        isset($lesson['type']) ? $lesson['type'] : ''
    );
}

function buildScheduleDiffDescription($oldData, $newData) {
    if (!$oldData || empty($oldData['schedule'])) {
        return 'Первинне формування розкладу з сайту.';
    }

    $days = array(
        'monday' => 'Понеділок',
        'tuesday' => 'Вівторок',
        'wednesday' => 'Середа',
        'thursday' => 'Четвер',
        'friday' => 'П’ятниця'
    );

    $diffs = array();

    foreach ($days as $dayKey => $dayName) {
        $oldLessonsMap = array();
        $newLessonsMap = array();

        if (isset($oldData['schedule'][$dayKey]['lessons'])) {
            foreach ($oldData['schedule'][$dayKey]['lessons'] as $l) {
                $oldLessonsMap[(int)$l['number']] = $l;
            }
        }
        if (isset($newData['schedule'][$dayKey]['lessons'])) {
            foreach ($newData['schedule'][$dayKey]['lessons'] as $l) {
                $newLessonsMap[(int)$l['number']] = $l;
            }
        }

        $dayDiffs = array();

        foreach ($oldLessonsMap as $num => $oldLesson) {
            if (!isset($newLessonsMap[$num])) {
                $oldDesc = escapeHtml(normalizeLessonForDiff($oldLesson));
                $dayDiffs[] = "❌ <b>{$num} пара:</b> зникла пара <i>{$oldDesc}</i>";
            }
        }

        foreach ($newLessonsMap as $num => $newLesson) {
            if (!isset($oldLessonsMap[$num])) {
                $newDesc = escapeHtml(normalizeLessonForDiff($newLesson));
                $dayDiffs[] = "✨ <b>{$num} пара:</b> з'явилася нова пара <i>{$newDesc}</i>";
                continue;
            }

            $oldDescRaw = normalizeLessonForDiff($oldLessonsMap[$num]);
            $newDescRaw = normalizeLessonForDiff($newLesson);
            $oldTime = isset($oldLessonsMap[$num]['time']) ? $oldLessonsMap[$num]['time'] : '';
            $newTime = isset($newLesson['time']) ? $newLesson['time'] : '';

            if ($oldDescRaw !== $newDescRaw || $oldTime !== $newTime) {
                $dayDiffs[] = "🔄 <b>{$num} пара:</b> змінено\n" .
                    "   Було: <s>" . escapeHtml($oldTime . ($oldTime !== '' ? ' — ' : '') . $oldDescRaw) . "</s>\n" .
                    "   Стало: <b>" . escapeHtml($newTime . ($newTime !== '' ? ' — ' : '') . $newDescRaw) . "</b>";
            }
        }

        if (!empty($dayDiffs)) {
            $diffs[] = "🗓 <b>{$dayName}:</b>\n" . implode("\n\n", $dayDiffs);
        }
    }

    if (empty($diffs)) {
        return 'Зміни вмісту розкладу не виявлені.';
    }

    return implode("\n\n", $diffs);
}

// ============================================================
// 7. ПОРІВНЯННЯ ЖИВОЇ СТОРІНКИ LPNU З ЛОКАЛЬНИМ HTML
// ============================================================
function extractLpnuScheduleBlock($html) {
    if ($html === null || $html === '') {
        return array('found' => false, 'text' => '');
    }

    if (class_exists('DOMDocument')) {
        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        if (@$dom->loadHTML(mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8'))) {
            $xpath = new DOMXPath($dom);
            $nodes = $xpath->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' view-content ')]");
            if ($nodes->length > 0) {
                $text = preg_replace('/\s+/u', ' ', trim($nodes->item(0)->textContent));
                libxml_clear_errors();
                return array('found' => true, 'text' => $text);
            }
        }
        libxml_clear_errors();
    }

    if (preg_match('/<div[^>]+class=["\'][^"\']*view-content[^"\']*["\'][^>]*>(.*?)<\/div>/is', $html, $m)) {
        $text = preg_replace('/\s+/u', ' ', trim(strip_tags($m[1])));
        return array('found' => true, 'text' => $text);
    }

    return array('found' => false, 'text' => preg_replace('/\s+/u', ' ', trim(strip_tags($html))));
}

function checkScheduleDifferenceDetailed($remote_url, $local_path) {
    if (!file_exists($local_path)) {
        return array('status' => 'ERROR_LOCAL', 'msg' => "Локальний HTML не знайдено: {$local_path}");
    }

    $opts = array(
        'http' => array(
            'method' => 'GET',
            'header' => "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36\r\n" .
                        "Accept-Language: uk,en;q=0.9\r\n",
            'timeout' => 8,
            'ignore_errors' => true
        ),
        'ssl' => array('verify_peer' => false, 'verify_peer_name' => false)
    );

    $remote_html = @file_get_contents($remote_url, false, stream_context_create($opts));
    if ($remote_html === false || trim($remote_html) === '') {
        return array('status' => 'ERROR_REMOTE', 'msg' => 'Не вдалося отримати сторінку student.lpnu.ua.');
    }

    $local_html = @file_get_contents($local_path);
    if ($local_html === false) {
        return array('status' => 'ERROR_LOCAL', 'msg' => "Не вдалося прочитати локальний HTML: {$local_path}");
    }

    $remote_data = extractLpnuScheduleBlock($remote_html);
    $local_data  = extractLpnuScheduleBlock($local_html);

    if (!$remote_data['found']) {
        return array('status' => 'UNCERTAIN', 'msg' => 'На живій сторінці не знайдено блок view-content.');
    }
    if (!$local_data['found']) {
        return array('status' => 'UNCERTAIN', 'msg' => 'У локальному HTML не знайдено блок view-content.');
    }

    if ($remote_data['text'] !== $local_data['text']) {
        return array(
            'status' => 'CHANGED',
            'remote_html' => $remote_html,
            'local_html' => $local_html
        );
    }

    return array('status' => 'NO_CHANGE');
}

// ============================================================
// 8. ДЕЛЬТА-ІСТОРІЯ НА ТЕЛЕФОНІ
// ============================================================
function sched_calc_diff($old, $new, $path = array()) {
    $diffs = array();

    if (!is_array($old) || !is_array($new)) {
        if ($old !== $new) {
            $diffs[] = array('path' => $path, 'action' => 'modify', 'old' => $old, 'new' => $new);
        }
        return $diffs;
    }

    foreach ($old as $k => $v) {
        $p = array_merge($path, array($k));
        if (!array_key_exists($k, $new)) {
            $diffs[] = array('path' => $p, 'action' => 'remove', 'old' => $v, 'new' => null);
        } elseif (is_array($v) && is_array($new[$k])) {
            $diffs = array_merge($diffs, sched_calc_diff($v, $new[$k], $p));
        } elseif ($v !== $new[$k]) {
            $diffs[] = array('path' => $p, 'action' => 'modify', 'old' => $v, 'new' => $new[$k]);
        }
    }

    foreach ($new as $k => $v) {
        if (!array_key_exists($k, $old)) {
            $p = array_merge($path, array($k));
            $diffs[] = array('path' => $p, 'action' => 'add', 'old' => null, 'new' => $v);
        }
    }

    return $diffs;
}

function sched_apply_rollback(&$data, $changes) {
    $rev = array_reverse($changes);

    foreach ($rev as $ch) {
        $path = isset($ch['path']) && is_array($ch['path']) ? $ch['path'] : array();
        if (empty($path)) continue;

        $curr = &$data;
        for ($i = 0; $i < count($path) - 1; $i++) {
            $k = $path[$i];
            if (!isset($curr[$k]) || !is_array($curr[$k])) {
                $curr[$k] = array();
            }
            $curr = &$curr[$k];
        }

        $last = $path[count($path) - 1];
        $act = isset($ch['action']) ? $ch['action'] : '';

        if ($act === 'modify' || $act === 'remove') {
            $curr[$last] = isset($ch['old']) ? $ch['old'] : null;
        } elseif ($act === 'add') {
            unset($curr[$last]);
        }
        unset($curr);
    }
}

function sched_get_versions($hist_dir, $sched_file) {
    if (!is_dir($hist_dir)) {
        @mkdir($hist_dir, 0777, true);
    }

    $files = glob($hist_dir . '/*.json');
    $versions = array();
    foreach ($files as $f) {
        $num = (int)pathinfo($f, PATHINFO_FILENAME);
        if ($num > 0) $versions[] = $num;
    }
    sort($versions, SORT_NUMERIC);

    if (empty($versions) && file_exists($sched_file)) {
        $current = json_decode(file_get_contents($sched_file), true);
        if (is_array($current)) {
            $snapshot = array(
                'version' => 1,
                'date' => date('d.m.Y H:i'),
                'type' => 'snapshot',
                'summary' => 'Базовий стан розкладу',
                'full_data' => $current
            );
            jsonWrite($hist_dir . '/1.json', $snapshot);
            $versions[] = 1;
        }
    }

    return $versions;
}

function sched_record_delta($hist_dir, $oldData, $newData, $summary) {
    if (!is_dir($hist_dir)) {
        @mkdir($hist_dir, 0777, true);
    }

    $versions = sched_get_versions($hist_dir, '');
    $last = !empty($versions) ? (int)end($versions) : 0;
    if ($last < 1) {
        $last = 1;
    }

    $changes = sched_calc_diff($oldData, $newData);
    if (empty($changes)) {
        return array('changed' => false, 'version' => $last, 'changes' => array());
    }

    $newVersion = $last + 1;
    $payload = array(
        'version' => $newVersion,
        'date' => date('d.m.Y H:i'),
        'type' => 'delta',
        'summary' => $summary,
        'changes' => $changes
    );

    if (!jsonWrite($hist_dir . '/' . $newVersion . '.json', $payload)) {
        return array('changed' => true, 'version' => $newVersion, 'saved' => false, 'changes' => $changes);
    }

    return array('changed' => true, 'version' => $newVersion, 'saved' => true, 'changes' => $changes);
}

function applyScheduleUpdate($newHtml, $localHtmlPath, $jsonPath, $group = 'ІВ-22', $histDir = '') {
    if ($histDir === '') {
        $histDir = dirname($jsonPath) . '/history';
    }

    ensureParentDir($localHtmlPath);
    ensureParentDir($jsonPath);

    $startDate = '2026-09-01';
    $oldData = null;

    if (file_exists($jsonPath)) {
        $oldData = json_decode(file_get_contents($jsonPath), true);
        if (is_array($oldData) && !empty($oldData['startDate'])) {
            $startDate = $oldData['startDate'];
        }
    }

    $compiledData = compileLpnuHtmlToJson($newHtml, $group, $startDate, true);

    $newHasLessons = false;
    foreach ($compiledData['schedule'] as $dayInfo) {
        if (!empty($dayInfo['lessons'])) {
            $newHasLessons = true;
            break;
        }
    }
    if (!$newHasLessons) {
        return array(
            'ok' => false,
            'diff_text' => 'Новий HTML не містить розпізнаних пар. Файли не змінено.',
            'schedule' => $oldData
        );
    }

    $diffDescription = buildScheduleDiffDescription($oldData, $compiledData);

    sched_get_versions($histDir, $jsonPath);

    if (is_array($oldData)) {
        $delta = sched_record_delta($histDir, $oldData, $compiledData, strip_tags($diffDescription));
        if (isset($delta['saved']) && $delta['saved'] === false) {
            return array(
                'ok' => false,
                'diff_text' => 'Зміни знайдено, але не вдалося записати delta-історію. Оновлення скасовано для безпеки.',
                'schedule' => $oldData
            );
        }
    }

    if (@file_put_contents($localHtmlPath, $newHtml, LOCK_EX) === false) {
        return array('ok' => false, 'diff_text' => 'Не вдалося записати локальний HTML.', 'schedule' => $oldData);
    }
    if (jsonWrite($jsonPath, $compiledData) === false) {
        return array('ok' => false, 'diff_text' => 'Не вдалося записати schedule.json.', 'schedule' => $oldData);
    }

    return array(
        'ok' => true,
        'diff_text' => $diffDescription,
        'schedule' => $compiledData
    );
}

// ============================================================
// 9. GITHUB SYNC
// ============================================================
function gh_api_call($gh_url, $method = 'GET', $payload = null, $token = null) {
    global $config;

    if ($token === null || $token === '') {
        $token = isset($config['github_token']) ? trim((string)$config['github_token']) : '';
    }

    $headers = "User-Agent: PHP-PWS-Bot\r\n" .
               "Accept: application/vnd.github+json\r\n";
    if ($token !== '') {
        $headers .= "Authorization: Bearer {$token}\r\n";
    }
    if ($payload !== null) {
        $headers .= "Content-Type: application/json\r\n";
    }

    $opts = array(
        'http' => array(
            'method' => $method,
            'header' => $headers,
            'content' => $payload !== null ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null,
            'ignore_errors' => true,
            'timeout' => 15
        ),
        'ssl' => array(
            'verify_peer' => false,
            'verify_peer_name' => false
        )
    );

    $res = @file_get_contents($gh_url, false, stream_context_create($opts));
    $status = 0;
    if (isset($http_response_header) && is_array($http_response_header)) {
        foreach ($http_response_header as $headerLine) {
            if (preg_match('{HTTP/\S+\s+(\d{3})}', $headerLine, $m)) {
                $status = (int)$m[1];
                break;
            }
        }
    }

    return array(
        'status' => $status,
        'data' => json_decode((string)$res, true),
        'raw' => $res
    );
}

function github_push_schedule($repo, $schedule_path, $diff_text = 'Оновлено розклад занять') {
    global $config, $github_owner;

    $token = isset($config['github_token']) ? trim((string)$config['github_token']) : '';
    $owner = isset($config['github_owner']) ? trim((string)$config['github_owner']) : $github_owner;

    if ($owner === '' || $token === '') {
        return array('ok' => false, 'msg' => 'У config.json не вказано github_owner або github_token.');
    }
    if (!file_exists($schedule_path)) {
        return array('ok' => false, 'msg' => "Файл розкладу не знайдено: {$schedule_path}");
    }

    $sched_raw = file_get_contents($schedule_path);
    if ($sched_raw === false) {
        return array('ok' => false, 'msg' => 'Не вдалося прочитати schedule.json.');
    }

    $api_base = "https://api.github.com/repos/{$owner}/{$repo}/contents/live";

    $res_live = gh_api_call("{$api_base}/schedule_live.json?ref=main", 'GET', null, $token);
    $sha_live = ($res_live['status'] === 200 && isset($res_live['data']['sha'])) ? $res_live['data']['sha'] : null;

    $res_ver = gh_api_call("{$api_base}/version.json?ref=main", 'GET', null, $token);
    $sha_ver = null;
    $curr_ver = 1;

    if ($res_ver['status'] === 200 && isset($res_ver['data']['sha'])) {
        $sha_ver = $res_ver['data']['sha'];
        $ver_json = isset($res_ver['data']['content'])
            ? json_decode(base64_decode(preg_replace('/\s+/', '', $res_ver['data']['content'])), true)
            : null;
        if (is_array($ver_json) && isset($ver_json['version'])) {
            $curr_ver = max(1, (int)$ver_json['version']);
        }
    }

    $new_ver = $curr_ver + 1;

    $p_live = array(
        'message' => "Auto-sync schedule [v{$new_ver}] [skip ci]",
        'content' => base64_encode($sched_raw),
        'branch' => 'main'
    );
    if ($sha_live) $p_live['sha'] = $sha_live;

    $put_live = gh_api_call("{$api_base}/schedule_live.json", 'PUT', $p_live, $token);
    if ($put_live['status'] !== 200 && $put_live['status'] !== 201) {
        $detail = isset($put_live['data']['message']) ? $put_live['data']['message'] : 'невідома помилка';
        return array('ok' => false, 'msg' => "HTTP {$put_live['status']} при записі schedule_live.json: {$detail}");
    }

    $ver_payload = array(
        'version' => $new_ver,
        'updated_at' => date('d.m.Y H:i'),
        'diff' => $diff_text
    );
    $p_ver = array(
        'message' => "Bump version to {$new_ver} [skip ci]",
        'content' => base64_encode(json_encode($ver_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)),
        'branch' => 'main'
    );
    if ($sha_ver) $p_ver['sha'] = $sha_ver;

    $put_ver = gh_api_call("{$api_base}/version.json", 'PUT', $p_ver, $token);
    if ($put_ver['status'] !== 200 && $put_ver['status'] !== 201) {
        $detail = isset($put_ver['data']['message']) ? $put_ver['data']['message'] : 'невідома помилка';
        return array('ok' => false, 'msg' => "Розклад записано, але version.json не оновився (HTTP {$put_ver['status']}): {$detail}");
    }

    return array('ok' => true, 'version' => $new_ver);
}

// ============================================================
// 10. РОЗКЛАД: ВИВЕДЕННЯ / ФІЛЬТРАЦІЯ
// ============================================================
function getWeekType($target_time, $start_date_str) {
    $start_ts = strtotime('Monday this week', strtotime($start_date_str));
    $week_diff = floor(($target_time - $start_ts) / 604800) + 1;
    return ($week_diff % 2 !== 0) ? 'num' : 'den';
}

function getValidLessons($lessons_array, $user_sub, $week_type) {
    $valid = array();

    if (!is_array($lessons_array)) return $valid;

    foreach ($lessons_array as $lesson) {
        if (!empty($lesson['subgroups'])) {
            $filtered_subs = array();
            foreach ($lesson['subgroups'] as $sub) {
                if (isset($sub['weeks']) && $sub['weeks'] !== 'all' && $sub['weeks'] !== $week_type) continue;
                if (isset($sub['group']) && $sub['group'] !== 'all' && $user_sub !== 'all' && $sub['group'] !== $user_sub) continue;
                $filtered_subs[] = $sub;
            }
            if (!empty($filtered_subs)) {
                $lesson['subgroups'] = $filtered_subs;
                $valid[] = $lesson;
            }
        } elseif (!empty($lesson['subject'])) {
            if (isset($lesson['weeks']) && $lesson['weeks'] !== 'all' && $lesson['weeks'] !== $week_type) continue;
            $valid[] = $lesson;
        }
    }

    return $valid;
}

function formatLesson($lesson, $user_sub) {
    $type_map = array(
        'lecture' => 'Лекція',
        'practical' => 'Практика',
        'lab' => 'Лабораторна'
    );

    $number = isset($lesson['number']) ? $lesson['number'] : '?';
    $time = isset($lesson['time']) ? $lesson['time'] : '';
    $text = "🔹 <b>{$number} пара</b> (" . escapeHtml($time) . ")\n";

    if (!empty($lesson['subgroups'])) {
        foreach ($lesson['subgroups'] as $sub) {
            $tags = array();
            if ($user_sub === 'all') {
                if (isset($sub['group']) && $sub['group'] === 'sub1') $tags[] = '1 п/г';
                if (isset($sub['group']) && $sub['group'] === 'sub2') $tags[] = '2 п/г';
            }

            $tag_str = !empty($tags) ? '<b>[' . implode(', ', $tags) . ']</b> ' : '';
            $subject = isset($sub['subject']) ? $sub['subject'] : '';
            $text .= '    🔸 ' . $tag_str . escapeHtml($subject) . "\n";

            if (!empty($sub['type'])) {
                $t_type = isset($type_map[$sub['type']]) ? $type_map[$sub['type']] : $sub['type'];
                $text .= '       🏷 <i>' . escapeHtml($t_type) . "</i>\n";
            }
            if (!empty($sub['teacher'])) $text .= '       👨‍🏫 <i>' . escapeHtml($sub['teacher']) . "</i>\n";
            if (!empty($sub['room'])) $text .= '       📍 <i>' . escapeHtml($sub['room']) . "</i>\n";
        }
    } else {
        $subject = isset($lesson['subject']) ? $lesson['subject'] : '';
        $text .= '    🔸 ' . escapeHtml($subject) . "\n";

        if (!empty($lesson['type']) && $lesson['type'] !== 'mixed') {
            $t_type = isset($type_map[$lesson['type']]) ? $type_map[$lesson['type']] : $lesson['type'];
            $text .= '       🏷 <i>' . escapeHtml($t_type) . "</i>\n";
        }
        if (!empty($lesson['teacher'])) $text .= '       👨‍🏫 <i>' . escapeHtml($lesson['teacher']) . "</i>\n";
        if (!empty($lesson['room'])) $text .= '       📍 <i>' . escapeHtml($lesson['room']) . "</i>\n";
    }

    return $text . "\n";
}

function getDayScheduleText($json_data, $target_time, $user_sub, $header_prefix = '') {
    if (!$json_data || empty($json_data['schedule'])) {
        return '❌ <b>Помилка читання розкладу!</b>';
    }

    $day_key = strtolower(date('l', $target_time));
    $start_date = !empty($json_data['startDate']) ? $json_data['startDate'] : '2026-09-01';
    $week_type = getWeekType($target_time, $start_date);
    $week_name = ($week_type === 'num') ? 'Чисельник' : 'Знаменник';

    if (!isset($json_data['schedule'][$day_key]) || empty($json_data['schedule'][$day_key]['lessons'])) {
        $d_name = isset($json_data['schedule'][$day_key]['name']) ? $json_data['schedule'][$day_key]['name'] : 'Цей день';
        return '📅 <b>' . escapeHtml($header_prefix . $d_name) . "</b> (<i>{$week_name}</i>)\n\nПар немає! 😎";
    }

    $day_info = $json_data['schedule'][$day_key];
    $valid_lessons = getValidLessons($day_info['lessons'], $user_sub, $week_type);

    if (empty($valid_lessons)) {
        return '📅 <b>' . escapeHtml($header_prefix . $day_info['name']) . "</b> (<i>{$week_name}</i>)\n\nДля твоєї підгрупи пар немає! 😎";
    }

    $reply = '📅 <b>' . escapeHtml($header_prefix . $day_info['name']) . "</b> (<i>{$week_name}</i>)\n\n";
    foreach ($valid_lessons as $lesson) {
        $reply .= formatLesson($lesson, $user_sub);
    }
    return $reply;
}

// ============================================================
// 11. ОЧИСТКА ЧЕРГИ TELEGRAM + СОКЕТ
// ============================================================
// Надійне скидання черги (drop_pending_updates) + фіксація актуального last_update
@file_get_contents($url . 'deleteWebhook?drop_pending_updates=true', false, $ctx);

$flush = @file_get_contents($url . 'getUpdates?offset=-1&limit=1', false, $ctx);
if ($flush) {
    $flush_data = json_decode($flush, true);
    if (!empty($flush_data['result'])) {
        $last_item = end($flush_data['result']);
        if (isset($last_item['update_id'])) {
            $last_update = (int)$last_item['update_id'];
            @file_get_contents($url . 'getUpdates?offset=' . ($last_update + 1) . '&limit=1', false, $ctx);
        }
    }
}

$local_socket = @stream_socket_server("tcp://127.0.0.1:{$bot_port}", $errno, $errstr);
if ($local_socket) {
    stream_set_blocking($local_socket, false);
}

sendMessage(
    $admin_id,
    "🟢 <b>Бот онлайн!</b>\nОсновна версія запущена. Порт: {$bot_port}.",
    null,
    $url,
    $ctx
);

// ============================================================
// 12. ГОЛОВНИЙ ЦИКЛ
// ============================================================
while (true) {
    clearstatcache();

    // --------------------------------------------------------
    // TCP-команди від пульта керування
    // --------------------------------------------------------
    if ($local_socket) {
        $conn = @stream_socket_accept($local_socket, 0);
        if ($conn) {
            $cmd = trim((string)@fread($conn, 4096));
            if ($cmd === '/kill' || $cmd === 'KILL') {
                @fclose($conn);
                @fclose($local_socket);
                exit();
            }
            @fclose($conn);
        }
    }

    // --------------------------------------------------------
    // Кеші
    // --------------------------------------------------------
    if (file_exists($prefs_file) && filemtime($prefs_file) > $time_prefs) {
        $tmp = json_decode(@file_get_contents($prefs_file), true);
        if (is_array($tmp)) $cache_prefs = $tmp;
        $time_prefs = filemtime($prefs_file);
    }
    $prefs = $cache_prefs;

    if (file_exists($json_path) && filemtime($json_path) > $time_schedule) {
        $tmp = json_decode(@file_get_contents($json_path), true);
        if (is_array($tmp)) $cache_schedule = $tmp;
        $time_schedule = filemtime($json_path);
    }
    $json_data = $cache_schedule;

    // --------------------------------------------------------
    // Фонові сповіщення та автоматичний шпигун
    // --------------------------------------------------------
    if (time() - $last_notif_check >= 30) {
        $last_notif_check = time();
        $date_str = date('Y-m-d');
        $today_key = strtolower(date('l'));
        $now = time();
        $now_hi = date('H:i');

        // Автоспостерігач LPNU (тільки для main, без extras у фоні)
        $day_of_week = (int)date('N', $now);
        if ($auto_check_date !== $date_str) {
            $today_midnight = strtotime($date_str . ' 00:00:00');
            if ($day_of_week === 6) {
                $auto_check_date = $date_str;
                $auto_check_target_ts = 0;
            } elseif ($day_of_week === 7) {
                $auto_check_target_ts = $today_midnight + rand(73800, 75600);
            } else {
                $auto_check_target_ts = $today_midnight + rand(19800, 21600);
            }
        }

        $can_spy = !isset($config['enable_spy']) || $config['enable_spy'] === true;
        if ($can_spy && $auto_check_target_ts > 0 && $now >= $auto_check_target_ts && $auto_check_date !== $date_str) {
            $auto_check_date = $date_str;
            $last_global_check = $now;

            $check_res = checkScheduleDifferenceDetailed($lpnu_schedule_url, $local_html_path);

            if ($check_res['status'] === 'CHANGED') {
                $update_result = applyScheduleUpdate($check_res['remote_html'], $local_html_path, $json_path, $group_name, $AULINKS_HIST_DIR);

                if (!empty($update_result['ok'])) {
                    $diff_text = $update_result['diff_text'];
                    $cache_schedule = $update_result['schedule'];
                    $time_schedule = file_exists($json_path) ? filemtime($json_path) : time();

                    sendMessage(
                        $admin_id,
                        "🚨 <b>РОЗКЛАД ОНОВЛЕНО АВТОМАТИЧНО!</b> 🚨\n\n" .
                        "Ось деталі змін:\n" . $diff_text . "\n\n" .
                        "Розклад оновлено локально та в боті.",
                        null,
                        $url,
                        $ctx
                    );

                    broadcastWithThrottling(
                        $users_file,
                        "📢 <b>Увага! Оновлено розклад занять!</b>\n\n" .
                        $diff_text . "\n\n<i>Бот уже показує новий розклад.</i> ✨",
                        $url,
                        $ctx,
                        $admin_id
                    );

                    $gh = github_push_schedule($target_repo, $json_path, 'Auto-update: ' . date('d.m.Y H:i') . "\n" . strip_tags($diff_text));
                    if (!$gh['ok']) {
                        sendMessage($admin_id, "⚠️ <b>GitHub sync не виконано:</b>\n" . escapeHtml($gh['msg']), null, $url, $ctx);
                    }
                } else {
                    sendMessage($admin_id, "⚠️ <b>Шпигун знайшов різницю, але оновлення не застосовано:</b>\n" . escapeHtml($update_result['diff_text']), null, $url, $ctx);
                }
            } elseif ($check_res['status'] === 'ERROR_REMOTE' || $check_res['status'] === 'ERROR_LOCAL' || $check_res['status'] === 'UNCERTAIN') {
                sendMessage(
                    $admin_id,
                    "⚠️ <b>Шпигун LPNU:</b> " . escapeHtml($check_res['msg']),
                    null,
                    $url,
                    $ctx
                );
            }
        }

        // ----------------------------------------------------
        // Динамічні сповіщення про пари
        // ----------------------------------------------------
        if (file_exists($state_file) && filemtime($state_file) > $time_state) {
            $tmp = json_decode(@file_get_contents($state_file), true);
            if (is_array($tmp)) $cache_state = $tmp;
            $time_state = filemtime($state_file);
        }

        $state = $cache_state;
        if (!isset($state['date']) || $state['date'] !== $date_str) {
            $state = array('date' => $date_str, 'sent' => array());
        }

        if ($json_data && isset($json_data['schedule'][$today_key])) {
            $start_date = !empty($json_data['startDate']) ? $json_data['startDate'] : '2026-09-01';
            $week_type = getWeekType($now, $start_date);
            $state_changed = false;

            foreach ($prefs as $pref_chat_id => $u_prefs) {
                $user_sub = isset($u_prefs['subgroup']) ? $u_prefs['subgroup'] : 'all';

                // Застосовуємо персональний розклад з extras для кожного користувача
                $u_json_data = ex_user_schedule($config, $json_data, $u_prefs);
                $lessons = isset($u_json_data['schedule'][$today_key]['lessons']) ? $u_json_data['schedule'][$today_key]['lessons'] : array();
                $valid_lessons = getValidLessons($lessons, $user_sub, $week_type);

                if (empty($valid_lessons)) continue;

                $first_lesson = $valid_lessons[0];
                $last_lesson = end($valid_lessons);

                // Перша пара — за 1.5 години
                $first_times = preg_split('/[\-–]/u', (string)$first_lesson['time']);
                if (count($first_times) >= 2) {
                    $first_start_ts = strtotime($date_str . ' ' . trim($first_times[0]));
                    $morning_trigger = $first_start_ts - (90 * 60);

                    if ($now >= $morning_trigger && $now < $first_start_ts) {
                        $notif_id = $pref_chat_id . '_morning';
                        if (!isset($state['sent'][$notif_id])) {
                            sendMessage($pref_chat_id, "🔔 <b>Пора збиратись на пару:</b>\n\n" . formatLesson($first_lesson, $user_sub), null, $url, $ctx);
                            $state['sent'][$notif_id] = true;
                            $state_changed = true;
                        }
                    }
                }

                // Наступні пари — за 5 хв до кінця попередньої
                foreach ($valid_lessons as $index => $lesson) {
                    if ($index === 0) continue;
                    $prev_lesson = $valid_lessons[$index - 1];
                    $prev_times = preg_split('/[\-–]/u', (string)$prev_lesson['time']);
                    if (count($prev_times) < 2) continue;
                    $prev_end_ts = strtotime($date_str . ' ' . trim($prev_times[1]));
                    $trigger_time = $prev_end_ts - (5 * 60);

                    if ($now >= $trigger_time && $now < $prev_end_ts) {
                        $notif_id = $pref_chat_id . '_next_' . $lesson['number'];
                        if (!isset($state['sent'][$notif_id])) {
                            sendMessage($pref_chat_id, "🔜 <b>Наступна пара:</b>\n\n" . formatLesson($lesson, $user_sub), null, $url, $ctx);
                            $state['sent'][$notif_id] = true;
                            $state_changed = true;
                        }
                    }
                }

                // Кінець дня — через 5 хв після останньої пари
                $last_times = preg_split('/[\-–]/u', (string)$last_lesson['time']);
                if (count($last_times) >= 2) {
                    $last_end_ts = strtotime($date_str . ' ' . trim($last_times[1]));
                    $evening_trigger = $last_end_ts + (5 * 60);
                    if ($now >= $evening_trigger && $now < $evening_trigger + 300) {
                        $notif_id = $pref_chat_id . '_evening';
                        if (!isset($state['sent'][$notif_id])) {
                            $u_name = isset($u_prefs['first_name']) ? trim($u_prefs['first_name']) : '';
                            $bye_msg = $u_name !== ''
                                ? '🎉 <b>Сьогодні все! Відпочивай, ' . escapeHtml($u_name) . '!</b> 🍻'
                                : '🎉 <b>На сьогодні всі пари закінчились! Гарного відпочинку!</b> 🍻';
                            sendMessage($pref_chat_id, $bye_msg, null, $url, $ctx);
                            $state['sent'][$notif_id] = true;
                            $state_changed = true;
                        }
                    }
                }

                // Щоденний розклад о 17:00
                if (!empty($u_prefs['n_daily']) && $now_hi === '17:00') {
                    $notif_id = $pref_chat_id . '_daily_1700';
                    if (!isset($state['sent'][$notif_id])) {
                        $next_ts = ($today_key === 'friday' || $today_key === 'saturday')
                            ? strtotime('next monday')
                            : strtotime('tomorrow');
                        $prefix = ($today_key === 'friday' || $today_key === 'saturday') ? 'Понеділок, ' : 'Завтра, ';
                        sendMessage($pref_chat_id, getDayScheduleText($u_json_data, $next_ts, $user_sub, $prefix), null, $url, $ctx);
                        $state['sent'][$notif_id] = true;
                        $state_changed = true;
                    }
                }
            }

            if ($state_changed) {
                jsonWrite($state_file, $state);
                $cache_state = $state;
                $time_state = time();
            }
        }
    }

    // --------------------------------------------------------
    // Telegram getUpdates
    // --------------------------------------------------------
    $res = @file_get_contents($url . 'getUpdates?offset=' . ($last_update + 1) . '&timeout=10', false, $ctx);
    if ($res !== false) {
        $data = json_decode($res, true);
        if (!empty($data['result'])) {
            foreach ($data['result'] as $update) {
                if (!isset($update['update_id'])) continue;
                $last_update = $update['update_id'];

                $chat_id = isset($update['message']['chat']['id'])
                    ? (string)$update['message']['chat']['id']
                    : (isset($update['callback_query']['message']['chat']['id'])
                        ? (string)$update['callback_query']['message']['chat']['id']
                        : '0');

                if ($chat_id !== '0') {
                    if (isset($anti_spam[$chat_id]) && time() - $anti_spam[$chat_id] < 1) {
                        continue;
                    }
                    $anti_spam[$chat_id] = time();
                }

                // Ігноруємо застарілі повідомлення після рестарту чи сну процесу (> 120 сек)
                if (isset($update['message']['date'])) {
                    $msg_ts = (int)$update['message']['date'];

                    // Надіслано ще до запуску цього процесу — тихо пропускаємо
                    if ($msg_ts < ($bot_start_ts - 5)) {
                        continue;
                    }

                    // Процес прокинувся із затримкою > 2 хв — не видаємо розклад за інший день
                    if ((time() - $msg_ts) > 120) {
                        if ($chat_id !== '0' && isset($update['message']['text'])) {
                            sendMessage(
                                $chat_id,
                                '⏳ Запит від <b>' . date('H:i', $msg_ts) . '</b> надійшов із затримкою. Будь ласка, натисніть кнопку ще раз.',
                                null,
                                $url,
                                $ctx
                            );
                        }
                        continue;
                    }
                }

                // Web App data зі щоденника
                if (isset($update['message']['web_app_data'])) {
                    $new_hw_json = $update['message']['web_app_data']['data'];
                    @file_put_contents($hw_file, $new_hw_json, LOCK_EX);
                    $cache_hw = $new_hw_json;
                    $time_hw = time();
                    sendMessage($chat_id, '✅ <b>Щоденник успішно оновлено!</b>', null, $url, $ctx);
                    continue;
                }

                // Inline-кнопки налаштувань
                if (isset($update['callback_query'])) {
                    $cq = $update['callback_query'];
                    $msg_id = isset($cq['message']['message_id']) ? $cq['message']['message_id'] : 0;
                    $action = isset($cq['data']) ? $cq['data'] : '';

                    if (!isset($prefs[$chat_id])) $prefs[$chat_id] = array();

                    $menu = 'main';
                    $menu_text = "⚙️ <b>Налаштування:</b>";

                    if (strpos($action, 'set_') === 0) {
                        $prefs[$chat_id]['subgroup'] = str_replace('set_', '', $action);
                    } elseif ($action === 'menu_notif') {
                        $menu = 'notif';
                        $menu_text = '🔔 <b>Сповіщення:</b>';
                    } elseif ($action === 'menu_extras') {
                        $menu = 'extras';
                        $menu_text = '📑 <b>Додаткові розклади:</b>';
                    } elseif ($action === 'menu_main') {
                        $menu = 'main';
                    } elseif (strpos($action, 'ex_toggle_') === 0) {
                        $ex_key = substr($action, 10);
                        if (!isset($prefs[$chat_id]['extras']) || !is_array($prefs[$chat_id]['extras'])) {
                            $prefs[$chat_id]['extras'] = array();
                        }
                        $cur = !empty($prefs[$chat_id]['extras'][$ex_key]);
                        $prefs[$chat_id]['extras'][$ex_key] = !$cur;
                        $menu = 'extras';
                        $menu_text = '📑 <b>Додаткові розклади:</b>';
                    } elseif ($action === 'toggle_changes') {
                        $prefs[$chat_id]['n_changes'] = !isset($prefs[$chat_id]['n_changes']) || !$prefs[$chat_id]['n_changes'];
                        $menu = 'notif';
                        $menu_text = '🔔 <b>Сповіщення:</b>';
                    } elseif ($action === 'toggle_daily') {
                        $prefs[$chat_id]['n_daily'] = !isset($prefs[$chat_id]['n_daily']) || !$prefs[$chat_id]['n_daily'];
                        $menu = 'notif';
                        $menu_text = '🔔 <b>Сповіщення:</b>';
                    }

                    if ($action !== 'ignore') {
                        jsonWrite($prefs_file, $prefs);
                        $cache_prefs = $prefs;
                        if ($msg_id) {
                            editMessage($chat_id, $msg_id, $menu_text, getSettingsKeyboard($chat_id, $prefs, $menu, $config), $url, $ctx);
                        }
                    }

                    answerCallback($cq['id'], 'Оновлено!', $url, $ctx);
                    continue;
                }

                if (!isset($update['message']['text'])) continue;

                $raw_text = trim((string)$update['message']['text']);
                if ($raw_text === '') continue;

                ensureParentDir($users_file);
                @file_put_contents($users_file, $chat_id . "\n", FILE_APPEND | LOCK_EX);

                $first_name = isset($update['message']['from']['first_name']) ? trim((string)$update['message']['from']['first_name']) : '';
                if (!isset($prefs[$chat_id])) $prefs[$chat_id] = array();
                if ($first_name !== '' && (!isset($prefs[$chat_id]['first_name']) || $prefs[$chat_id]['first_name'] !== $first_name)) {
                    $prefs[$chat_id]['first_name'] = $first_name;
                    jsonWrite($prefs_file, $prefs);
                    $cache_prefs = $prefs;
                }

                $user_sub = isset($prefs[$chat_id]['subgroup']) ? $prefs[$chat_id]['subgroup'] : 'all';
                $is_adm = ((string)$chat_id === (string)$admin_id);

                // Отримуємо персональний розклад (merge обраних extra) ДЛЯ ДАНОГО chat_id
                $user_json_data = ex_user_schedule($config, $json_data, $prefs[$chat_id]);

                // ------------------------------------------------
                // Аліаси клавіатури
                // ------------------------------------------------
                $btn_aliases = array(
                    '📅 Сьогодні' => '/day',
                    '🗓 Завтра' => '/tomorrow',
                    '⏭ Наст. тиждень' => '/nextweek',
                    '📚 All' => '/all',
                    'All' => '/all',
                    'all' => '/all',
                    'Алл' => '/all',
                    'алл' => '/all',
                    '❓ Help' => '/help',
                    'Help' => '/help',
                    'help' => '/help',
                    'Хелп' => '/help',
                    'хелп' => '/help',
                    '⚙️ Налаштування' => '/settings',
                    '🛠 Оновити сайт' => '/sync_site'
                );

                $text = isset($btn_aliases[$raw_text]) ? $btn_aliases[$raw_text] : $raw_text;

                // ------------------------------------------------
                // Нормалізація Telegram-команд
                // ------------------------------------------------
                $halit_layout_map = array(
                    'й'=>'q','ц'=>'w','у'=>'e','к'=>'r','е'=>'t','н'=>'y','г'=>'u','ш'=>'i','щ'=>'o','з'=>'p','х'=>'[','ї'=>']',
                    'ф'=>'a','і'=>'s','в'=>'d','а'=>'f','п'=>'g','р'=>'h','о'=>'j','л'=>'k','д'=>'l','ж'=>';','є'=>"'",
                    'я'=>'z','ч'=>'x','с'=>'c','м'=>'v','и'=>'b','т'=>'n','ь'=>'m','б'=>',','ю'=>'.'
                );

                if ($text !== '' && isset($text[0]) && $text[0] === '/') {
                    $halit_parts = preg_split('/\s+/', $text, 2);
                    $halit_cmd = isset($halit_parts[0]) ? $halit_parts[0] : '';
                    $halit_args = isset($halit_parts[1]) ? $halit_parts[1] : '';
                    $halit_at = strpos($halit_cmd, '@');

                    if ($halit_at !== false) {
                        $halit_base = substr($halit_cmd, 0, $halit_at);
                        $halit_suffix = substr($halit_cmd, $halit_at);
                        $halit_cmd = strtr($halit_base, $halit_layout_map) . $halit_suffix;
                    } else {
                        $halit_cmd = strtr($halit_cmd, $halit_layout_map);
                    }

                    $text = $halit_cmd . ($halit_args !== '' ? ' ' . $halit_args : '');
                }

                $command_parts = preg_split('/\s+/', $text, 2);
                $command_name = isset($command_parts[0]) ? strtolower($command_parts[0]) : '';
                $command_arg = isset($command_parts[1]) ? trim($command_parts[1]) : '';
                if (strpos($command_name, '@') !== false) {
                    $command_name = explode('@', $command_name, 2)[0];
                }

                // DIRECT /day HANDLER
                if ($command_name === '/day') {
                    sendMessage(
                        $chat_id,
                        getDayScheduleText($user_json_data, time(), $user_sub, 'Сьогодні, '),
                        null,
                        $url,
                        $ctx
                    );
                    continue;
                }

                if ($command_name === '/sync') {
                    $text = '/sync_site' . ($command_arg !== '' ? ' ' . $command_arg : '');
                } elseif ($command_name === '/check') {
                    $text = '/check' . ($command_arg !== '' ? ' ' . $command_arg : '');
                } elseif ($command_name === '/speed') {
                    $text = '/speed';
                } elseif ($command_name === '/help') {
                    $text = '/help';
                } elseif ($command_name === '/start') {
                    $text = '/start';
                } elseif ($command_name !== '' && $command_name[0] === '/') {
                    $text = $command_name . ($command_arg !== '' ? ' ' . $command_arg : '');
                }

                // ------------------------------------------------
                // /help
                // ------------------------------------------------
                if ($text === '/help') {
                    $reply = "📚 <b>Доступні команди:</b>\n\n" .
                        "/day — розклад на сьогодні\n" .
                        "/tomorrow — розклад на завтра\n" .
                        "/nextweek — розклад на наступний тиждень\n" .
                        "/all — весь поточний тиждень\n" .
                        "/check — перевірити зміни на сайті LPNU\n" .
                        "/site — відкрити веб-розклад\n" .
                        "/hw — відкрити спільний щоденник\n" .
                        "/settings — підгрупа, сповіщення та дод. розклади";

                    if ($is_adm) {
                        $reply .= "\n\n🛠 <b>Адмін:</b>\n" .
                            "/speed — симуляція сповіщень на 14 днів\n" .
                            "/check force — примусова перевірка LPNU\n" .
                            "/sync_site — синхронізувати сайт\n" .
                            "/history — локальна delta-історія\n" .
                            "/rollback — відкотити останню delta\n" .
                            "/kill — зупинити бота";
                    }

                    sendMessage($chat_id, $reply, null, $url, $ctx);
                    continue;
                }

                // ------------------------------------------------
                // /start
                // ------------------------------------------------
                if ($text === '/start') {
                    sendMessage(
                        $chat_id,
                        "👋 <b>Привіт!</b>\n\nОбирай потрібну дію на кнопках нижче.",
                        getBotMainKeyboard($is_adm),
                        $url,
                        $ctx
                    );
                    continue;
                }

                // ------------------------------------------------
                // /site
                // ------------------------------------------------
                if ($text === '/site') {
                    sendMessage(
                        $chat_id,
                        '🌐 <b>Веб-розклад</b>\n\n<a href="' . escapeHtml($web_app_url) . '">Відкрити веб-розклад</a>',
                        null,
                        $url,
                        $ctx
                    );
                    continue;
                }

                // ------------------------------------------------
                // /speed — симуляція сповіщень на 14 днів
                // ------------------------------------------------
                if ($text === '/speed') {
                    if (!$is_adm) {
                        sendMessage($chat_id, '⛔ Доступ лише для адміністратора.', null, $url, $ctx);
                        continue;
                    }
                    if (!$user_json_data) {
                        sendMessage($chat_id, '❌ <b>Помилка:</b> розклад не завантажено.', null, $url, $ctx);
                        continue;
                    }

                    $reply = "🚀 <b>СИМУЛЯЦІЯ: ГРАФІК СПОВІЩЕНЬ (14 ДНІВ)</b>\n<i>Підгрупа: " . escapeHtml($user_sub) . "</i>\n\n";
                    $start_sim_ts = strtotime('next monday');
                    $start_date_cfg = !empty($user_json_data['startDate']) ? $user_json_data['startDate'] : '2026-09-01';

                    for ($i = 0; $i < 14; $i++) {
                        $sim_ts = $start_sim_ts + ($i * 86400);
                        $day_key = strtolower(date('l', $sim_ts));
                        if ($day_key === 'saturday' || $day_key === 'sunday') continue;

                        $week_type = getWeekType($sim_ts, $start_date_cfg);
                        $valid = array();
                        if (isset($user_json_data['schedule'][$day_key]['lessons'])) {
                            $valid = getValidLessons($user_json_data['schedule'][$day_key]['lessons'], $user_sub, $week_type);
                        }

                        if (!empty($valid)) {
                            $reply .= '📅 <b>' . date('d.m.Y', $sim_ts) . ' (' . ($week_type === 'num' ? 'Чисельник' : 'Знаменник') . ")</b>\n";

                            $first = $valid[0];
                            $ftimes = preg_split('/[\-–]/u', (string)$first['time']);
                            if (count($ftimes) >= 2) {
                                $m_time = date('H:i', strtotime(trim($ftimes[0])) - 90 * 60);
                                $reply .= "  🕒 {$m_time} → 🔔 Збиратись (" . $first['number'] . " пара)\n";
                            }

                            foreach ($valid as $idx => $l) {
                                if ($idx === 0) continue;
                                $prev = $valid[$idx - 1];
                                $ptimes = preg_split('/[\-–]/u', (string)$prev['time']);
                                if (count($ptimes) >= 2) {
                                    $n_time = date('H:i', strtotime(trim($ptimes[1])) - 5 * 60);
                                    $reply .= "  🕒 {$n_time} → 🔜 Наступна (" . $l['number'] . " пара)\n";
                                }
                            }

                            $last = end($valid);
                            $ltimes = preg_split('/[\-–]/u', (string)$last['time']);
                            if (count($ltimes) >= 2) {
                                $e_time = date('H:i', strtotime(trim($ltimes[1])) + 5 * 60);
                                $reply .= "  🕒 {$e_time} → 🎉 Сьогодні все!\n";
                            }
                            $reply .= "  🕒 17:00 → 📅 Розклад на завтра\n\n";
                        }
                    }

                    sendMessage($chat_id, $reply, null, $url, $ctx);
                    continue;
                }

                // ------------------------------------------------
                // /check /check force
                // ------------------------------------------------
                if (strpos($text, '/check') === 0) {
                    $force = $is_adm && trim($text) === '/check force';

                    if (!$is_adm && isset($user_check_cooldowns[$chat_id])) {
                        $time_since = time() - $user_check_cooldowns[$chat_id];
                        if ($time_since < 10800) {
                            $wait_m = (int)ceil((10800 - $time_since) / 60);
                            sendMessage($chat_id, "⏳ Ти вже надсилав запит нещодавно. Повторно перевірити можна через {$wait_m} хв.", null, $url, $ctx);
                            continue;
                        }
                    }

                    if (!$force && $last_global_check !== 0 && time() - $last_global_check < 3600) {
                        $last_time = date('H:i', $last_global_check);
                        sendMessage($chat_id, "ℹ️ Я перевіряв сайт нещодавно о <b>{$last_time}</b>. За цей час змін не зафіксовано 👌", null, $url, $ctx);
                        continue;
                    }

                    $last_global_check = time();
                    $user_check_cooldowns[$chat_id] = time();

                    sendMessage($chat_id, '⏳ <i>Звіряю актуальний розклад на сайті LPNU...</i>', null, $url, $ctx);
                    $check_res = checkScheduleDifferenceDetailed($lpnu_schedule_url, $local_html_path);

                    if ($check_res['status'] === 'ERROR_REMOTE' || $check_res['status'] === 'ERROR_LOCAL' || $check_res['status'] === 'UNCERTAIN') {
                        sendMessage($chat_id, '⚠️ <b>Перевірку не завершено:</b>\n' . escapeHtml($check_res['msg']), null, $url, $ctx);
                        continue;
                    }

                    if ($check_res['status'] === 'CHANGED') {
                        $update_result = applyScheduleUpdate($check_res['remote_html'], $local_html_path, $json_path, $group_name, $AULINKS_HIST_DIR);

                        if (empty($update_result['ok'])) {
                            sendMessage($chat_id, '⚠️ <b>Зміни знайдено, але оновлення не застосовано:</b>\n' . escapeHtml($update_result['diff_text']), null, $url, $ctx);
                            continue;
                        }

                        $diff_text = $update_result['diff_text'];
                        $cache_schedule = $update_result['schedule'];
                        $time_schedule = file_exists($json_path) ? filemtime($json_path) : time();

                        sendMessage(
                            $chat_id,
                            "✅ <b>Дякую за перевірку!</b>\nЗміни підтвердилися:\n\n" . $diff_text . "\n\n<i>Розклад у боті вже оновлено. Сповіщаю групу...</i>",
                            null,
                            $url,
                            $ctx
                        );

                        broadcastWithThrottling(
                            $users_file,
                            "📢 <b>Увага! Оновлено розклад занять!</b>\n\n" .
                            $diff_text . "\n\n<i>Бот уже показує новий розклад.</i> ✨",
                            $url,
                            $ctx,
                            $chat_id
                        );

                        $gh = github_push_schedule($target_repo, $json_path, 'Manual update: ' . date('d.m.Y H:i') . "\n" . strip_tags($diff_text));
                        if (!$gh['ok']) {
                            sendMessage($admin_id, "⚠️ <b>GitHub sync не виконано:</b>\n" . escapeHtml($gh['msg']), null, $url, $ctx);
                        }
                    } else {
                        sendMessage($chat_id, "👌 <b>Дякую за перевірку!</b>\nЯ щойно звірив сторінку Політеху — основний розклад у боті актуальний.", null, $url, $ctx);
                    }

                    // Швидка перевірка додаткових розкладів
                    $ex_reports = ex_refresh_all($config, $AULINKS_HIST_DIR);
                    if (!empty($ex_reports)) {
                        $ex_lines = array();
                        foreach ($ex_reports as $r) {
                            $ico = ($r['status'] === 'CHANGED') ? '🔄' : (($r['status'] === 'NO_CHANGE') ? '👌' : '⚠️');
                            $ex_lines[] = "{$ico} <b>{$r['name']}:</b> {$r['msg']}";
                        }
                        sendMessage($chat_id, "📑 <b>Додаткові розклади:</b>\n" . implode("\n", $ex_lines), null, $url, $ctx);
                    }
                    continue;
                }

                // ------------------------------------------------
                // /sync_site
                // ------------------------------------------------
                if ($text === '/sync_site') {
                    if (!$is_adm) {
                        sendMessage($chat_id, '⛔ Доступ лише для адміністратора.', null, $url, $ctx);
                        continue;
                    }

                    if (!file_exists($json_path)) {
                        sendMessage($chat_id, "❌ <b>schedule.json не знайдено:</b>\n<code>" . escapeHtml($json_path) . '</code>', null, $url, $ctx);
                        continue;
                    }

                    sendMessage($chat_id, "⏳ <b>Синхронізація з GitHub ({$target_repo})...</b>", null, $url, $ctx);
                    sched_get_versions($AULINKS_HIST_DIR, $json_path);
                    $gh = github_push_schedule($target_repo, $json_path, 'Ручна синхронізація через /sync_site');

                    if ($gh['ok']) {
                        sendMessage($chat_id, "✅ <b>Розклад успішно вивантажено!</b>\n📦 Репозиторій: <code>{$target_repo}</code>\n🏷 Версія: <b>#{$gh['version']}</b>", null, $url, $ctx);
                    } else {
                        sendMessage($chat_id, '❌ <b>Помилка GitHub:</b>\n' . escapeHtml($gh['msg']), null, $url, $ctx);
                    }
                    continue;
                }

                // ------------------------------------------------
                // /history
                // ------------------------------------------------
                if ($text === '/history') {
                    if (!$is_adm) {
                        sendMessage($chat_id, '⛔ Доступ лише для адміністратора.', null, $url, $ctx);
                        continue;
                    }

                    $versions = sched_get_versions($AULINKS_HIST_DIR, $json_path);
                    if (empty($versions)) {
                        sendMessage($chat_id, '📜 <b>Історія порожня.</b>', null, $url, $ctx);
                        continue;
                    }

                    $msg = "📜 <b>Локальна delta-історія:</b>\n\n";
                    foreach ($versions as $v) {
                        $f = $AULINKS_HIST_DIR . '/' . $v . '.json';
                        $d = file_exists($f) ? json_decode(file_get_contents($f), true) : null;
                        if (!is_array($d)) continue;
                        $type = (isset($d['type']) && $d['type'] === 'snapshot') ? '📦 База' : '⚡ Delta';
                        $dt = isset($d['date']) ? $d['date'] : '';
                        $summary = isset($d['summary']) ? strip_tags((string)$d['summary']) : '';
                        $msg .= "• <b>#{$v}</b> — {$type} — <i>" . escapeHtml($dt) . "</i>\n";
                        if ($summary !== '') {
                            $msg .= "  └ " . escapeHtml(mb_substr($summary, 0, 180, 'UTF-8')) . "\n";
                        }
                    }
                    $msg .= "\n⏪ Для скасування останньої зміни: <code>/rollback</code>";
                    sendMessage($chat_id, $msg, null, $url, $ctx);
                    continue;
                }

                // ------------------------------------------------
                // /rollback
                // ------------------------------------------------
                if ($text === '/rollback') {
                    if (!$is_adm) {
                        sendMessage($chat_id, '⛔ Доступ лише для адміністратора.', null, $url, $ctx);
                        continue;
                    }

                    if (!file_exists($json_path)) {
                        sendMessage($chat_id, '❌ schedule.json не знайдено.', null, $url, $ctx);
                        continue;
                    }

                    $versions = sched_get_versions($AULINKS_HIST_DIR, $json_path);
                    if (empty($versions)) {
                        sendMessage($chat_id, '⚠️ Історія розкладу порожня.', null, $url, $ctx);
                        continue;
                    }

                    $max_ver = (int)end($versions);
                    if ($max_ver <= 1) {
                        sendMessage($chat_id, '⚠️ <b>Відкат неможливий:</b> зараз активна базова версія #1.', null, $url, $ctx);
                        continue;
                    }

                    $patch_file = $AULINKS_HIST_DIR . '/' . $max_ver . '.json';
                    $patch = file_exists($patch_file) ? json_decode(file_get_contents($patch_file), true) : null;
                    $current_sched = json_decode(file_get_contents($json_path), true);

                    if (!is_array($patch) || !isset($patch['changes']) || !is_array($patch['changes']) || !is_array($current_sched)) {
                        sendMessage($chat_id, '❌ Не вдалося прочитати останню delta-версію.', null, $url, $ctx);
                        continue;
                    }

                    sched_apply_rollback($current_sched, $patch['changes']);
                    if (jsonWrite($json_path, $current_sched) === false) {
                        sendMessage($chat_id, '❌ Не вдалося записати відновлений schedule.json.', null, $url, $ctx);
                        continue;
                    }

                    @unlink($patch_file);
                    $new_curr = $max_ver - 1;
                    $cache_schedule = $current_sched;
                    $time_schedule = filemtime($json_path);

                    sendMessage($chat_id, "⏪ <b>Відкат виконано!</b>\nПовернуто локальний schedule.json з версії <b>#{$max_ver}</b> до <b>#{$new_curr}</b>.\n\n⏳ Синхронізую сайт...", null, $url, $ctx);

                    $gh = github_push_schedule($target_repo, $json_path, "Відкат локальної delta-версії #{$max_ver} → #{$new_curr}");
                    if ($gh['ok']) {
                        sendMessage($chat_id, "🚀 <b>Готово!</b> GitHub {$target_repo} тепер на версії <b>#{$gh['version']}</b>.", null, $url, $ctx);
                    } else {
                        sendMessage($chat_id, '⚠️ <b>Локальний відкат виконано, але GitHub не оновився:</b>\n' . escapeHtml($gh['msg']), null, $url, $ctx);
                    }
                    continue;
                }

                // ------------------------------------------------
                // /tomorrow
                // ------------------------------------------------
                if ($text === '/tomorrow') {
                    $target_time = strtotime('tomorrow');
                    if ((int)date('N', $target_time) >= 6) {
                        $target_time = strtotime('next monday');
                        $prefix = 'Понеділок, ';
                    } else {
                        $prefix = 'Завтра, ';
                    }
                    sendMessage($chat_id, getDayScheduleText($user_json_data, $target_time, $user_sub, $prefix), null, $url, $ctx);
                    continue;
                }

                // ------------------------------------------------
                // /nextweek
                // ------------------------------------------------
                if ($text === '/nextweek') {
                    if (!$user_json_data) {
                        sendMessage($chat_id, '❌ Помилка: розклад не завантажено.', null, $url, $ctx);
                        continue;
                    }

                    $target_time = time() + 7 * 86400;
                    $start_date = !empty($user_json_data['startDate']) ? $user_json_data['startDate'] : '2026-09-01';
                    $week_type = getWeekType($target_time, $start_date);
                    $reply = "⏭ <b>Розклад на наступний тиждень (" . ($week_type === 'num' ? 'Чисельник' : 'Знаменник') . ")</b>\n\n";

                    foreach (array('monday', 'tuesday', 'wednesday', 'thursday', 'friday') as $day) {
                        if (!isset($user_json_data['schedule'][$day])) continue;
                        $valid = getValidLessons($user_json_data['schedule'][$day]['lessons'], $user_sub, $week_type);
                        if (empty($valid)) continue;
                        $reply .= '🗓 <b>' . escapeHtml($user_json_data['schedule'][$day]['name']) . "</b>\n";
                        foreach ($valid as $l) $reply .= formatLesson($l, $user_sub);
                    }

                    sendMessage($chat_id, $reply, null, $url, $ctx);
                    continue;
                }

                // ------------------------------------------------
                // /all
                // ------------------------------------------------
                if ($text === '/all') {
                    if (!$user_json_data) {
                        sendMessage($chat_id, '❌ Помилка: розклад не завантажено.', null, $url, $ctx);
                        continue;
                    }

                    $start_date = !empty($user_json_data['startDate']) ? $user_json_data['startDate'] : '2026-09-01';
                    $week_type = getWeekType(time(), $start_date);
                    $reply = "📚 <b>Загальний розклад (Поточний тиждень: " . ($week_type === 'num' ? 'Чисельник' : 'Знаменник') . ")</b>\n\n";

                    foreach (array('monday', 'tuesday', 'wednesday', 'thursday', 'friday') as $day) {
                        if (!isset($user_json_data['schedule'][$day])) continue;
                        $valid = getValidLessons($user_json_data['schedule'][$day]['lessons'], $user_sub, $week_type);
                        if (empty($valid)) continue;
                        $reply .= '🗓 <b>' . escapeHtml($user_json_data['schedule'][$day]['name']) . "</b>\n";
                        foreach ($valid as $l) $reply .= formatLesson($l, $user_sub);
                    }

                    sendMessage($chat_id, $reply, null, $url, $ctx);
                    continue;
                }

                // ------------------------------------------------
                // /hw
                // ------------------------------------------------
                if ($text === '/hw') {
                    if (file_exists($hw_file)) {
                        $current_mtime = filemtime($hw_file);
                        if ($current_mtime > $time_hw) {
                            $cache_hw = (string)@file_get_contents($hw_file);
                            $time_hw = $current_mtime;
                        }
                    }

                    $full_url = $hw_app_url . '?hw=' . urlencode($cache_hw);
                    sendMessage(
                        $chat_id,
                        '📝 <b>Спільний щоденник</b>\n\nНатисни кнопку нижче, щоб відкрити або додати домашнє завдання!',
                        array(
                            'inline_keyboard' => array(
                                array(
                                    array('text' => '📝 Відкрити Щоденник', 'web_app' => array('url' => $full_url))
                                )
                            )
                        ),
                        $url,
                        $ctx
                    );
                    continue;
                }

                // ------------------------------------------------
                // /settings
                // ------------------------------------------------
                if ($text === '/settings') {
                    sendMessage($chat_id, '⚙️ <b>Налаштування:</b>', getSettingsKeyboard($chat_id, $prefs, 'main', $config), $url, $ctx);
                    continue;
                }

                // ------------------------------------------------
                // /kill
                // ------------------------------------------------
                if ($text === '/kill') {
                    if (!$is_adm) {
                        sendMessage($chat_id, '⛔ Доступ лише для адміністратора.', null, $url, $ctx);
                        continue;
                    }
                    sendMessage($chat_id, '☠️ Бот вимкнений.', null, $url, $ctx);
                    if ($local_socket) @fclose($local_socket);
                    exit();
                }

                // ------------------------------------------------
                // Невідома команда
                // ------------------------------------------------
                if (isset($text[0]) && $text[0] === '/') {
                    $reply = "📚 <b>Невідома команда.</b>\n\nНапиши /help, щоб побачити список доступних команд.";
                    sendMessage($chat_id, $reply, null, $url, $ctx);
                    continue;
                }
            }
        }
    }

    sleep(1);
}
?>