# Telegram Schedule Bot (LPNU / ІВ-22)

[Українська](#українська) | [English](#english)

---

## Українська

Telegram-бот для перегляду розкладу занять, відстеження змін на сайті Політеху, персональних налаштувань та керування процесом через веб-пульт.

### Середовище та історія розробки

Проєкт розроблено на **PHP 5.5.15** за допомогою **Palapa Web Server (версія 2.1.1)** на смартфоні **Samsung Galaxy Note 2** під управлінням **Android 4.4.2**.

Через особливості версії PHP (5.5.15) та мобільного середовища код написаний у сумісному стилі (використовується синтаксис масивів `array(...)`, кешування даних у циклі, захист від дублікатів через `flock` на `bot.lock` та локальний TCP-сокет для керуючих команд).

### Основні можливості

* **Перегляд розкладу:**
  * `/day` (`📅 Сьогодні`) — розклад на поточний день з урахуванням тижня (Чисельник / Знаменник) та підгрупи користувача.
  * `/tomorrow` (`🗓 Завтра`) — розклад на наступний навчальний день (у вихідні перемикає на понеділок).
  * `/all` (`📚 All`) — повний розклад на поточний тиждень.
  * `/nextweek` (`⏭ Наст. тиждень`) — розклад на наступний тиждень.
* **Персональні налаштування (`/settings`):**
  * Вибір підгрупи: `1-ша підгр.`, `2-га підгр.` або `Всі`.
  * Керування сповіщеннями: сповіщення про зміни розкладу та щоденний розклад о `17:00`.
  * Підключення додаткових/вибіркових розкладів із `extras.php` (за замовчуванням вимкнені, об'єднуються з базовим розкладом і сортуються за номером пари).
* **Автоматичні сповіщення про пари:**
  * За 1.5 години до початку першої пари — нагадування збиратися.
  * За 5 хвилин до кінця попередньої пари — сповіщення про наступну пару.
  * Через 5 хвилин після закінчення останньої пари — повідомлення про завершення дня.
* **Моніторинг сайту, delta-історія та GitHub sync:**
  * Фонова перевірка сторінки розкладу (у будні вранці, у неділю ввечері; у суботу автоперевірка вимкнена) та ручна перевірка через `/check` (адміністратору доступне `/check force`).
  * Порівняння вмісту блоку `view-content`, компіляція HTML у JSON, генерація опису змін (`diff`) і масова розсилка користувачам із тротлінгом.
  * Збереження локальних delta-змін у каталозі `history/` з можливістю перегляду (`/history`) та відкату останньої зміни (`/rollback`).
  * Вивантаження оновленого розкладу на GitHub (`schedule_live.json` та `version.json`) автоматично або через `/sync_site`.
* **Веб-інтерфейси та службові команди:**
  * `/site` — посилання на веб-розклад.
  * `/hw` — відкриття спільного щоденника через Telegram Web App.
  * `sandbox.php` — мінімальний веб-пульт для запуску/зупинки `bot.php`, перегляду стану/PID та журналу подій.
  * Команди адміністратора: `/speed` (симуляція графіка сповіщень на 14 днів), `/sync_site`, `/history`, `/rollback`, `/kill`.

### Як це працює

1. `sandbox.php` запускає `bot.php` у фоновому процесі через `exec` та перевіряє його PID у `/proc`.
2. `bot.php` працює в циклі (`while (true)`), опитує Telegram Bot API через `getUpdates` (з очищенням черги під час старту та відсіканням застарілих повідомлень) і перевіряє таймери сповіщень та автоперевірки.
3. Дані користувачів, стан надісланих сповіщень, кеш розкладу та delta-історія зберігаються у файлах, шляхи до яких задаються у `config.json`.

### Файли проєкту

* `bot.php` — головний файл бота: парсер/компілятор розкладу, логіка команд, сповіщення, delta-історія та GitHub sync.
* `extras.php` — модуль підтримки додаткових розкладів (`ex_list`, `ex_merge`, `ex_user_schedule`, `ex_refresh_all`).
* `sandbox.php` — веб-інтерфейс керування процесом бота та перегляду логів.
* `config.json` — налаштування групи, порту, шляхів до файлів, URL та додаткових розкладів.
* `keys.json` — ключі та ідентифікатори (`token`, `admin_id`, `github_token`).

### Швидкий старт

1. Розмістити файли проєкту в робочій директорії веб-сервера / PHP.
2. Заповнити `config.json` (шляхи до файлів, URL розкладу та веб-додатків) і `keys.json`.
3. Запустити `bot.php` напряму через CLI або відкрити `sandbox.php` у браузері та натиснути кнопку ввімкнення.

> **Безпека:** не публікуй у відкритому репозиторії реальні токени з `keys.json`, приватні шляхи чи персональні дані користувачів.

---

## English

A Telegram bot for checking class schedules, tracking schedule updates on the university website, customizing personal preferences, and managing the bot process via a web control panel.

### Development Environment & Background

The project was developed on **PHP 5.5.15** using **Palapa Web Server (version 2.1.1)** on a **Samsung Galaxy Note 2** running **Android 4.4.2**.

Due to PHP 5.5.15 constraints and the mobile runtime environment, the codebase uses compatible syntax (`array(...)`), in-loop file caching, duplicate-instance protection via `flock` on `bot.lock`, and a local TCP socket for control commands.

### Key Features

* **Schedule Viewing:**
  * `/day` (`📅 Сьогодні`) — today's schedule accounting for week parity (Numerator / Denominator) and the user's subgroup.
  * `/tomorrow` (`🗓 Завтра`) — schedule for the next class day (switches to Monday on weekends).
  * `/all` (`📚 All`) — full schedule for the current week.
  * `/nextweek` (`⏭ Наст. тиждень`) — schedule for next week.
* **Personal Settings (`/settings`):**
  * Subgroup selection: first subgroup, second subgroup, or all.
  * Notification controls: schedule change alerts and daily schedule digest at `17:00`.
  * Optional/elective schedules from `extras.php` (disabled by default, merged with the base schedule, and sorted by lesson number).
* **Automated Class Notifications:**
  * 1.5 hours before the first class — reminder to get ready.
  * 5 minutes before the end of the previous class — notification about the next class.
  * 5 minutes after the last class ends — end-of-day message.
* **Schedule Monitoring, Delta History & GitHub Sync:**
  * Background schedule checks (weekday mornings, Sunday evenings; disabled on Saturdays) and manual checks via `/check` (`/check force` for admins).
  * Comparison of the `view-content` block, HTML-to-JSON compilation, human-readable diff generation, and throttled user broadcasts.
  * Local delta history stored in `history/` with history viewing (`/history`) and rollback of the latest delta (`/rollback`).
  * Publishing updated schedule files (`schedule_live.json` and `version.json`) to GitHub automatically or via `/sync_site`.
* **Web Interfaces & Admin Commands:**
  * `/site` — link to the web schedule.
  * `/hw` — open the shared homework notebook via Telegram Web App.
  * `sandbox.php` — minimal web control panel to start/stop `bot.php`, view status/PID, and inspect event logs.
  * Admin commands: `/speed` (14-day notification schedule simulation), `/sync_site`, `/history`, `/rollback`, `/kill`.

### How It Works

1. `sandbox.php` starts `bot.php` in the background via `exec` and monitors its PID in `/proc`.
2. `bot.php` runs in a loop (`while (true)`), polls the Telegram Bot API via `getUpdates` (clearing pending updates on startup and skipping stale messages), and evaluates notification and auto-check timers.
3. User preferences, sent-notification state, schedule cache, and delta history are stored in files configured in `config.json`.

### Project Files

* `bot.php` — main bot script: schedule parser/compiler, command handlers, notifications, delta history, and GitHub sync.
* `extras.php` — module for extra/elective schedules (`ex_list`, `ex_merge`, `ex_user_schedule`, `ex_refresh_all`).
* `sandbox.php` — web interface for managing the bot process and viewing logs.
* `config.json` — configuration for group name, port, file paths, URLs, and extra schedules.
* `keys.json` — credentials and IDs (`token`, `admin_id`, `github_token`).

### Quick Start

1. Place the project files in your web server / PHP working directory.
2. Fill in `config.json` (file paths, schedule and web app URLs) and `keys.json`.
3. Run `bot.php` directly via CLI or open `sandbox.php` in a browser and click the toggle button.

> **Security:** do not commit real tokens from `keys.json`, private paths, or personal user data to a public repository.
```[cite: 1, 2, 3]
