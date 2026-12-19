# Облакин — backend

PHP 8.3.36 / Yii 2.0.55: JSON API, админка, серверный UI и консольные команды. Приложения и Composer находятся в `yii2/`; общие домены — `yii2/common/modules/`, сервисы — `yii2/common/services/`.

[Документация проекта](docs/README.md) · [Коллекция API](docs/operations/insomnia.md)

## Окружение и запуск

Новый сайт использует PostgreSQL. В production API, консоль, воркер и WebSocket берут подключение из пяти переменных `PG_DB_*` в `/var/www/api.ablakin.ru/.env`.

Из корня `back/`: `make up` или `docker-compose up -d`. `make init` включает удаление volumes, поэтому не использовать его для обычного запуска существующей БД. Порядок миграций чистой установки — в [yii2/README.md](yii2/README.md). Новый мир включается отдельно от установки схемы, по [плану запуска](docs/plan/2026-10-21-mvp-launch-readiness.md).

## Проверки

После установки зависимостей из `yii2/composer.lock`, из `yii2/`:

```sh
php tests/release/world-economy-profile.php
php -d extension=pdo_sqlite tests/release/auth-response.php
php -d extension=pdo_sqlite tests/release/world-economy-gameplay.php
```

Для локальных тестов без `ABL_TEST_DSN` нужны mbstring и pdo_sqlite. CI использует только PostgreSQL 16. Для воспроизведения подготовьте одноразовую БД `ablakin_ci` с учётными данными из [workflow](.github/workflows/backend-full.yml). Сценарии очищают схему `public`. На одной БД выполняйте группы строго последовательно.

```bash
(
set -e
export ABL_TEST_DSN='pgsql:host=127.0.0.1;port=5432;dbname=ablakin_ci'
for suite in core regression database-economy database-npc; do
    bash deploy/backend-checks.sh "$suite"
done
)
```

`make codecept` — отдельный набор common/frontend/backend. API-регрессии текущего CI запускаются release-скриптами; `api` не включён в корневой `yii2/codeception.yml`.

## Состояние на 30 октября 2026 года

Локальный MVP автоматически проверен. Следующий этап — ручной маршрут двух участников, затем отдельная production-подготовка. Денежное продолжение после исчерпания заказов/NPC-средств остаётся в [BAL:B3/B4](docs/plan/2026-10-15-world-economy-balance.md). [Очередь работ](docs/plan/README.md) и [правила разработки](agreements/general.md).
