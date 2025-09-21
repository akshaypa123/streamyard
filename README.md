# StreamYard POC (Laravel + WebRTC)

## Overview
POC implementing multi-camera live streaming, clip upload & playback, pre-recorded scheduling, and host/guest grid.

## Requirements
- PHP 8+, Composer, MySQL
- Node.js (for signaling)
- Laravel 10
- npm (for optional frontend libs)

## Quick start

1. Clone:
   git clone <repo> && cd streamyard-poc

2. Install PHP deps:
   composer install

3. Set .env (DB credentials & SIGNALING_SERVER_WS)
4. Generate app key:
   php artisan key:generate

5. Migrate:
   php artisan migrate

6. Storage link:
   php artisan storage:link

7. Start Laravel:
   php artisan serve --host=0.0.0.0 --port=8000

8. Start signaling server:
   cd signaling
   node server.js

9. (Optional) Start scheduler:
   php artisan schedule:work

10. Visit:
   http://localhost:8000
