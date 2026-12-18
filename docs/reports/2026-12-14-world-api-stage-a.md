# Совместимость API мира перед этапом B

14 декабря 2026 года · [План](../plan/done/2026-12-13-world-api-responses.md) · [Реестр 225 правил](2026-12-13-world-api-audit.md) · [Изменения и тесты c13cadd](https://github.com/fedornabilkin/ablaki/commit/c13cadd0b38ea128417b80d99465286a74f68365)

## Что проверяет этап A

Публичный формат остался прежним. [ListPage](../../yii2/common/modules/world/support/ListPage.php) вычисляет смещение и четыре поля `_meta` для пяти списков с фиксированным размером страницы. Страница начинается с 1. Для пустого набора `pageCount = 0`, для страницы за концом списка сохраняется запрошенный `currentPage`. Фильтры, порядок, выбор данных, права и дополнительные поля по-прежнему определяют сервисы. Пагинация Yii со ссылками и списки с курсором остаются отдельными.

| Задача | Успех и границы контракта | Отказ и приватность | Потребитель SPA |
| --- | --- | --- | --- |
| A2 | [Страницы][read] и [точные кратные 20][unit]. Для истории сноса остаётся node_id, для износа заголовок экземпляра и server_time, для профессий server_time. Проверены пустой поиск, фильтр профессии и граница между 20 и 21 достижением. | Страница 0 даёт 422, недоступная история сноса даёт 403 в [матрице][negative]. | [Снос][demolition], [износ][wear], [культуры][crops], [профессии][spa]. Для списка достижений отдельного адаптера в реестре нет. |
| A3 | [Площадь, казино, статистика, действия][read] и [счётчик][notice]. Публичная площадь содержит id, name, city_id и city_name. Для казино возвращается только node_id, для статистики только пары type и count, для счётчика только unread_count. | Казино требует входа и активного здания. В статистике исключается архивная ветвь. У посетителя разрешены code, allowed и reasons, у владельца стартовой стоянки возможны preview, execute и payload. Ответы различаются по смыслу, объединять их не требуется. | [Мир][spa], [центр уведомлений][inbox]. |
| A4 | [Состояние, HEAD, история и команда][craft]. У успешных вызовов есть Deprecation. История по умолчанию остаётся списком с заголовками пагинации, с envelope=1 содержит items и _meta. [Четыре пути OPTIONS][http] возвращают 204 без тела. | [Анонимные вызовы и методы][http], [чужая партия, повтор и конфликт ключа][craft]. Повтор с исходными слотами сохраняет результат. | [Крафт][legacy]. |
| A5 | [Дополнительные чтения][read], [сбор денег][world], [переименование][rename], [уведомления][notice] и поимённая таблица ниже. | [Исходные проверки][negative] оставлены в полном объёме. | По каждому пути указан модуль SPA в [реестре](2026-12-13-world-api-audit.md). |
| A6 | [Сравнение объекта, карточки и дерева][node] для стоянки и дочернего объекта до и после передачи владельцу. Сверяются ID, родитель, корень, название, тип, состояние, ревизия, владелец, вид строения и обе координаты. | Проверяются права и отсутствие закрытых настроек, параметров участка и финансовых ключей. [Дерево бюджетов][world] посетителю недоступно. | [Простые объекты][simple], [карточка и дерево][spa]. |

## Контрольные замеры

Исходный код `7e8205e` и изменения `c13cadd`. PHP 8.3.36, изолированная SQLite, данные из [world-domain-regression.php](../../yii2/tests/release/world-domain-regression.php) после проверки бюджетов. Вызовы выполнены через [fixtureApiRequest](../../yii2/tests/release/api-dispatch.php) с тестовой учётной записью 9001, площадь открыта гостем. В каждом замере один прогрев и пять чтений. Указана медиана времени обработки в приложении без сети. Считались исполнения SQL через `yii\db\Command::internalExecute` и байты подготовленного JSON без сжатия. Это ориентир для повторного сравнения на той же фикстуре. Производительность стенда по нему оценивать нельзя.

Сопоставлены 28 ответов. Для пяти списков это страницы 1, 2 и 99. Для остальных 13 чтений каждый вариант указан отдельно. После замены временных меток и случайных кодов `build-…` на стабильные значения совпали сериализованные данные с учётом типов и порядка, статусы и заголовки Yii. Количество SQL и байты совпали во всех 28 случаях. Для казино в этой выборке ожидается 404, отдельный тест с активным зданием проверяет 200.

| GET после /v1/ | HTTP | SQL | Байт | До, мс | После, мс |
| --- | ---: | ---: | ---: | ---: | ---: |
| `world/nodes/28/demolitions?page=1` | 200 | 29 | 93 | 5.17 | 2.87 |
| `world/equipment/1/wear?page=1` | 200 | 22 | 1174 | 1.61 | 1.33 |
| `world/crops?page=1` | 200 | 16 | 698 | 1.55 | 1.42 |
| `world/professions?page=1` | 200 | 18 | 848 | 1.45 | 1.34 |
| `world/achievements?page=1` | 200 | 15 | 80 | 1 | 1.09 |
| `world/square` | 200 | 2 | 71 | 0.46 | 0.39 |
| `world/casino` | 404 | 12 | 125 | 1.13 | 1.11 |
| `world/nodes/1/statistics` | 200 | 13 | 233 | 1.72 | 1.38 |
| `world/nodes/1/actions` | 200 | 23 | 1083 | 2.88 | 2.76 |
| `world/nodes/28/actions` | 200 | 25 | 467 | 3.08 | 2.83 |
| `world/nodes/28/statistics` | 200 | 13 | 64 | 1.41 | 1.37 |
| `notifications/unread-count` | 200 | 3 | 18 | 0.35 | 0.26 |
| `world/nodes/28` | 200 | 25 | 2215 | 3.35 | 2.91 |
| `world/objects/28` | 200 | 12 | 246 | 1.23 | 1.28 |
| `world/nodes/29` | 200 | 24 | 2146 | 3.01 | 2.91 |
| `world/objects/29` | 200 | 12 | 241 | 1.32 | 1.07 |
| `world/nodes/28/navigation?include=tree` | 200 | 44 | 15124 | 7.03 | 5.88 |
| `world/nodes/29/navigation?include=tree` | 200 | 44 | 13716 | 7 | 6.52 |

## Какие ручки пока проверяются только на отказ

Для каждого из 217 прикладных правил мира сопоставлены метод и путь из [каталога][catalog] с [матрицей][negative] и фактическими успешными вызовами через диспетчер Yii в [наборе мира][world]. Числовые ID при сравнении заменены на `{id}`. Служебный OPTIONS и семь правил крафта учитываются отдельно. Повторные запросы и разные роли для одного пути считаются один раз. Вызов доменного метода не подтверждает успешный ответ API.

| Группа | 200 в основной матрице | 4xx в основной матрице | Из них дополнительно проверен 200 | Остаётся проверить 200 |
| --- | ---: | ---: | ---: | ---: |
| GET | 36 | 34 | 28 | 6 |
| POST | 0 | 147 | 8 | 139 |
| Всего | 36 | 181 | 36 | 145 |

До этапа A успешный ответ проходил для 45 разных операций. Теперь для 72. Новые проверки охватывают 27 чтений. Без подтверждённого успеха остались чтения кухни, рынка, расширения оборудования, предметов на земле, склада здания и добычи. Для них и 139 операций записи ниже приведены условия будущих тестов. До смены представления соответствующего семейства следует добавить вызовы с этими данными.

## Все 181 отрицательный пример

В колонке 200 ссылка ведёт к постоянному успешному сценарию. Прочерк означает отсутствие такого сценария в проверенном наборе. Последняя колонка задаёт роль, объект и минимальную подготовку. Точный состав запроса определяется действующим контроллером из реестра. Для расчёта и исполнения указаны отдельные строки. При исполнении с подтверждением передать выданные расчётом `quote_id` и `expected_revisions` с теми же входными данными и уникальным ключом операции. Для повтора использовать исходный ключ. У прямых команд и отметок прочтения свои правила. Для старых `collect` и `pay` проверять успешный сценарий только на одноразовой старой схеме. При автоматических перечислениях сохраняется отказ `AUTOMATIC_SETTLEMENT`.

| Операция | Защищённый отказ | 200 | Данные для успешного вызова |
| --- | --- | --- | --- |
| `POST /v1/notifications/{id}/read` | 404 NOTIFICATION_NOT_FOUND | [200][notice] | Получатель, своё уведомление и текущий счётчик |
| `POST /v1/notifications/read-all` | 422 INVALID_REQUEST_KEY | [200][notice] | Получатель с непрочитанными, заголовок Idempotency-Key |
| `POST /v1/world/achievements/publish` | 422 INVALID_ACHIEVEMENT | — | Администратор, новый код, имя и причина публикации достижения |
| `POST /v1/world/achievements/publish-preview` | 422 INVALID_ACHIEVEMENT | — | Администратор, новый код, имя и причина публикации достижения |
| `GET /v1/world/activity` | 422 INVALID_ID | [200][world] | Участник с личной лентой, scope=personal |
| `POST /v1/world/activity/absence/read` | 422 INVALID_VERSION | — | Владелец сводки, ID своего периода и version из двух чисел |
| `POST /v1/world/beds/{id}/cancel` | 422 INVALID_COMMAND | — | Владелец, активный цикл культуры на грядке до завершения |
| `POST /v1/world/beds/{id}/cancel-preview` | 403 BED_UNAVAILABLE | — | Владелец, активный цикл культуры на грядке до завершения |
| `GET /v1/world/beds/{id}/cultivation` | 403 BED_UNAVAILABLE | [200][read] | Владелец открытой грядки, ID грядки |
| `POST /v1/world/beds/{id}/dig` | 422 INVALID_COMMAND | — | Работник с доступом, открытая пустая грядка и исправная лопата |
| `POST /v1/world/beds/{id}/dig-preview` | 403 BED_UNAVAILABLE | — | Работник с доступом, открытая пустая грядка и исправная лопата |
| `POST /v1/world/beds/{id}/harvest` | 422 INVALID_COMMAND | — | Работник, созревший цикл и свободное место на складе урожая |
| `POST /v1/world/beds/{id}/harvest-preview` | 403 BED_UNAVAILABLE | — | Работник, созревший цикл и свободное место на складе урожая |
| `POST /v1/world/beds/{id}/sow` | 422 INVALID_ID | — | Работник, вскопанная грядка, опубликованная культура и семена |
| `POST /v1/world/beds/{id}/sow-preview` | 422 INVALID_ID | — | Работник, вскопанная грядка, опубликованная культура и семена |
| `POST /v1/world/beds/{id}/water` | 422 INVALID_COMMAND | — | Работник, посеянная культура в сроке полива и запас воды |
| `POST /v1/world/beds/{id}/water-preview` | 403 BED_UNAVAILABLE | — | Работник, посеянная культура в сроке полива и запас воды |
| `POST /v1/world/builds` | 422 INVALID_BUILD | — | Владелец родительского узла, разрешённый шаблон, свободная клетка и материалы |
| `POST /v1/world/builds/{id}/cancel` | 422 INVALID_REQUEST_KEY | — | Владелец, стройка в состоянии, допускающем отмену |
| `POST /v1/world/builds/{id}/heartbeat` | 422 INVALID_REQUEST_KEY | — | Работник на стройке с начатой сменой и временем для зачёта |
| `POST /v1/world/builds/{id}/settings` | 422 INVALID_REQUEST_KEY | — | Владелец стройки, имя, бюджет труда и достаточные средства |
| `POST /v1/world/builds/{id}/start` | 422 INVALID_REQUEST_KEY | — | Работник на месте доступной стройки, свободная смена и остаток работ |
| `POST /v1/world/builds/{id}/stop` | 422 INVALID_REQUEST_KEY | — | Участник со своей незавершённой сменой на стройке |
| `GET /v1/world/casino` | 404 CASINO_UNAVAILABLE | [200][read] | Участник, активное здание казино на стоянке включённого NPC |
| `POST /v1/world/crops/publish` | 422 INVALID_CROP | — | Администратор, код и параметры культуры, существующие семена, вода и продукт |
| `POST /v1/world/crops/publish-preview` | 422 INVALID_CROP | — | Администратор, код и параметры культуры, существующие семена, вода и продукт |
| `POST /v1/world/economy/buy-elixir` | 422 INVALID_ID | — | Игрок с кредитами, продаваемый эликсир и место в инвентаре |
| `POST /v1/world/economy/food` | 422 INVALID_CODE | — | Голодный участник, доступное блюдо, кухня и средства на порцию |
| `POST /v1/world/economy/goals/claim` | 422 INVALID_CODE | — | Игрок с выполненной, ещё не оплаченной целью и обеспеченной наградой |
| `POST /v1/world/economy/goals/fund` | 403 FORBIDDEN | — | Уполномоченный плательщик, цель и положительная сумма из доступного источника |
| `GET /v1/world/economy/kitchen/{id}` | 403 KITCHEN_UNAVAILABLE | — | Посетитель у открытой кухни, здание с доступным меню |
| `POST /v1/world/economy/storage/{id}/expand` | 422 INVALID_COMMAND | — | Владелец, доступный склад с политикой роста, размер пакета и средства |
| `POST /v1/world/economy/storage/{id}/expand-preview` | 422 INVALID_CODE | — | Владелец, доступный склад с политикой роста, размер пакета и средства |
| `GET /v1/world/events` | 422 INVALID_ID | [200][read] | Участник, видимая стоянка, node_id |
| `GET /v1/world/markets/{id}` | 409 MARKET_UNAVAILABLE | — | Покупатель, действующий рынок города и доступные торговые партии |
| `POST /v1/world/markets/{id}/trade` | 422 INVALID_TRADE | — | Торговец в городе, ID города, партия, направление, количество, версия профиля и согласованная цена |
| `POST /v1/world/nodes/{id}/archive` | 403 FORBIDDEN | — | Управляющий, доступный для архивации свободный узел без блокирующих зависимостей |
| `POST /v1/world/nodes/{id}/archive-preview` | 403 FORBIDDEN | — | Управляющий, доступный для архивации свободный узел без блокирующих зависимостей |
| `POST /v1/world/nodes/{id}/budget-collect` | 422 INVALID_COLLECTION_LEVEL | [200][world] | Владелец, родитель и свой потомок со свободным остатком, level=all |
| `POST /v1/world/nodes/{id}/budget-collect-preview` | 422 INVALID_COLLECTION_LEVEL | [200][world] | Владелец, родитель и свой потомок со свободным остатком, level=all |
| `POST /v1/world/nodes/{id}/budget-grant` | 422 INVALID_GRANT | — | Владелец, бюджет источника, свой потомок destination_node_id, сумма и назначение |
| `POST /v1/world/nodes/{id}/budget-grant-preview` | 422 INVALID_GRANT | — | Владелец, бюджет источника, свой потомок destination_node_id, сумма и назначение |
| `GET /v1/world/nodes/{id}/building-operation` | 403 BUILDING_OWNER_REQUIRED | [200][read] | Владелец действующего здания, ID здания |
| `POST /v1/world/nodes/{id}/building-pause` | 422 INVALID_COMMAND | — | Владелец, действующее здание с разрешённой остановкой |
| `POST /v1/world/nodes/{id}/building-pause-preview` | 403 BUILDING_OWNER_REQUIRED | — | Владелец, действующее здание с разрешённой остановкой |
| `GET /v1/world/nodes/{id}/building-repair` | 403 BUILDING_OWNER_REQUIRED | [200][read] | Владелец здания, разрешено чтение состояния ремонта |
| `POST /v1/world/nodes/{id}/building-repair` | 422 INVALID_COMMAND | — | Владелец, повреждённое здание, разрешённый ремонт и материалы |
| `POST /v1/world/nodes/{id}/building-repair-preview` | 403 BUILDING_OWNER_REQUIRED | — | Владелец, повреждённое здание, разрешённый ремонт и материалы |
| `POST /v1/world/nodes/{id}/building-resume` | 422 INVALID_COMMAND | — | Владелец, остановленное здание в рабочем состоянии |
| `POST /v1/world/nodes/{id}/building-resume-preview` | 403 BUILDING_OWNER_REQUIRED | — | Владелец, остановленное здание в рабочем состоянии |
| `GET /v1/world/nodes/{id}/campsite` | 403 CAMPSITE_OWNER_REQUIRED | [200][read] | Участник со своей стартовой стоянкой без купленного огорода |
| `POST /v1/world/nodes/{id}/collect` | 422 INVALID_COMMAND | — | Владелец казны со свободными поступлениями на схеме до автоматического расчёта |
| `POST /v1/world/nodes/{id}/collect-preview` | 403 FINANCE_OWNER_REQUIRED | — | Владелец казны со свободными поступлениями на схеме до автоматического расчёта |
| `GET /v1/world/nodes/{id}/construction` | 403 CONSTRUCTION_FORBIDDEN | [200][read] | Владелец участка, доступ на чтение строительства |
| `POST /v1/world/nodes/{id}/construction-cancel` | 422 INVALID_COMMAND | — | Владелец, отменяемая стройка на участке и ревизия работы |
| `POST /v1/world/nodes/{id}/construction-cancel-preview` | 403 CONSTRUCTION_FORBIDDEN | — | Владелец, отменяемая стройка на участке и ревизия работы |
| `POST /v1/world/nodes/{id}/construction-pause` | 422 INVALID_COMMAND | — | Владелец участка, действующая стройка до завершения |
| `POST /v1/world/nodes/{id}/construction-pause-preview` | 403 CONSTRUCTION_FORBIDDEN | — | Владелец участка, действующая стройка до завершения |
| `POST /v1/world/nodes/{id}/construction-resume` | 422 INVALID_COMMAND | — | Владелец участка, стройка на паузе |
| `POST /v1/world/nodes/{id}/construction-resume-preview` | 403 CONSTRUCTION_FORBIDDEN | — | Владелец участка, стройка на паузе |
| `POST /v1/world/nodes/{id}/demolish` | 422 INVALID_COMMAND | — | Владелец, купленная постройка на своём участке без содержимого и договоров |
| `POST /v1/world/nodes/{id}/demolish-preview` | 403 DEMOLITION_OWNER_REQUIRED | — | Владелец, купленная постройка на своём участке без содержимого и договоров |
| `GET /v1/world/nodes/{id}/demolition` | 403 DEMOLITION_OWNER_REQUIRED | [200][read] | Владелец здания без покупки, снос недоступен, plot_id равен null |
| `GET /v1/world/nodes/{id}/demolitions` | 403 DEMOLITION_OWNER_REQUIRED | [200][read] | Владелец участка, история может быть пустой |
| `POST /v1/world/nodes/{id}/equipment-expand` | 422 INVALID_EXPANSION | — | Владелец купленной комнаты, политика, закрытая ячейка и оплата |
| `POST /v1/world/nodes/{id}/equipment-expand-preview` | 422 INVALID_EXPANSION | — | Владелец купленной комнаты, политика, закрытая ячейка и оплата |
| `GET /v1/world/nodes/{id}/equipment-expansion` | 403 EXPANSION_OWNER_REQUIRED | — | Владелец купленной комнаты с политикой расширения и местами оборудования |
| `GET /v1/world/nodes/{id}/finance-hierarchy` | 403 FINANCE_OWNER_REQUIRED | [200][read] | Владелец родительского узла со счётом |
| `POST /v1/world/nodes/{id}/finance-policy` | 422 INVALID_FINANCE_POLICY | — | Управляющий, область отчислений, разрешённая ставка и право публикации |
| `POST /v1/world/nodes/{id}/finance-policy-preview` | 422 INVALID_FINANCE_POLICY | — | Управляющий, область отчислений, разрешённая ставка и право публикации |
| `GET /v1/world/nodes/{id}/finance-report` | 403 FINANCE_OWNER_REQUIRED | [200][read] | Владелец, участок с бюджетом и доступным отчётом |
| `GET /v1/world/nodes/{id}/garden` | 403 GARDEN_SITE_REQUIRED | [200][read] | Участник, своя стартовая стоянка до приобретения огорода |
| `POST /v1/world/nodes/{id}/garden-buy` | 422 INVALID_GARDEN | — | Владелец стоянки без огорода, предложение города и средства на покупку |
| `POST /v1/world/nodes/{id}/garden-buy-preview` | 422 INVALID_GARDEN | — | Владелец стоянки без огорода, предложение города и средства на покупку |
| `POST /v1/world/nodes/{id}/garden-expand` | 422 INVALID_GARDEN | — | Владелец огорода, закрытая грядка, действующая политика и бюджет |
| `POST /v1/world/nodes/{id}/garden-expand-preview` | 422 INVALID_GARDEN | — | Владелец огорода, закрытая грядка, действующая политика и бюджет |
| `POST /v1/world/nodes/{id}/garden-publish` | 422 INVALID_GARDEN | — | Управляющий поселения, название огорода, цена покупки и базовая стоимость |
| `POST /v1/world/nodes/{id}/garden-publish-preview` | 422 INVALID_GARDEN | — | Управляющий поселения, название огорода, цена покупки и базовая стоимость |
| `POST /v1/world/nodes/{id}/garden-withdraw` | 422 INVALID_COMMAND | — | Управляющий поселения, действующее предложение огорода |
| `POST /v1/world/nodes/{id}/garden-withdraw-preview` | 403 GARDEN_SITE_REQUIRED | — | Управляющий поселения, действующее предложение огорода |
| `GET /v1/world/nodes/{id}/ground` | 409 TRAVEL_REQUIRED | — | Участник на месте без активного перехода, ID текущего объекта |
| `POST /v1/world/nodes/{id}/ground-drop` | 422 INVALID_COMMAND | — | Игрок на свалке, непустой слот рюкзака и количество |
| `POST /v1/world/nodes/{id}/ground-pick` | 422 INVALID_COMMAND | — | Игрок на месте, доступная находка и свободная ёмкость |
| `GET /v1/world/nodes/{id}/harvest` | 404 STORAGE_UNAVAILABLE | [200][read] | Владелец, объект с активным складом урожая |
| `POST /v1/world/nodes/{id}/harvest-buy` | 422 INVALID_HARVEST | — | Покупатель, доступная партия на продаже, объём, средства и место назначения |
| `POST /v1/world/nodes/{id}/harvest-buy-preview` | 422 INVALID_HARVEST | — | Покупатель, доступная партия на продаже, объём, средства и место назначения |
| `POST /v1/world/nodes/{id}/harvest-price` | 422 INVALID_HARVEST | — | Владелец склада урожая, материал и разрешённая цена |
| `POST /v1/world/nodes/{id}/harvest-price-preview` | 422 INVALID_HARVEST | — | Владелец склада урожая, материал и разрешённая цена |
| `POST /v1/world/nodes/{id}/harvest-withdraw` | 422 INVALID_HARVEST | — | Владелец, партия урожая и допустимое хранилище назначения |
| `POST /v1/world/nodes/{id}/harvest-withdraw-preview` | 422 INVALID_HARVEST | — | Владелец, партия урожая и допустимое хранилище назначения |
| `GET /v1/world/nodes/{id}/housing` | 403 HOUSING_OWNER_REQUIRED | [200][read] | Владелец участка, состояние доступности жилья |
| `POST /v1/world/nodes/{id}/housing-leave` | 422 INVALID_COMMAND | — | Жилец, активное назначение ночлега в объекте |
| `POST /v1/world/nodes/{id}/housing-leave-preview` | 403 HOUSING_OWNER_REQUIRED | — | Жилец, активное назначение ночлега в объекте |
| `POST /v1/world/nodes/{id}/housing-lodge` | 422 INVALID_COMMAND | — | Жилец, доступное жильё со свободным местом |
| `POST /v1/world/nodes/{id}/housing-lodge-preview` | 403 HOUSING_OWNER_REQUIRED | — | Жилец, доступное жильё со свободным местом |
| `POST /v1/world/nodes/{id}/invest` | 422 INVALID_INVESTMENT | [200][world] | Участник, кошелёк с 1 Cr, объект со счётом, сумма строкой и назначение |
| `POST /v1/world/nodes/{id}/invest-preview` | 422 INVALID_INVESTMENT | — | Участник, кошелёк с 1 Cr, объект со счётом, сумма строкой и назначение |
| `POST /v1/world/nodes/{id}/map-buy` | 422 INVALID_MAP_CELL | — | Владелец, исследованная доступная ячейка, координаты и средства |
| `POST /v1/world/nodes/{id}/map-buy-preview` | 422 INVALID_MAP_CELL | — | Владелец, исследованная доступная ячейка, координаты и средства |
| `POST /v1/world/nodes/{id}/map-explore` | 422 INVALID_MAP_CELL | — | Владелец карты, неисследованная доступная ячейка и координаты |
| `POST /v1/world/nodes/{id}/map-explore-preview` | 422 INVALID_MAP_CELL | — | Владелец карты, неисследованная доступная ячейка и координаты |
| `POST /v1/world/nodes/{id}/move` | 403 FORBIDDEN | — | Управляющий, переносимый узел и разрешённый новый родитель вне поддерева |
| `POST /v1/world/nodes/{id}/move-preview` | 403 FORBIDDEN | — | Управляющий, переносимый узел и разрешённый новый родитель вне поддерева |
| `GET /v1/world/nodes/{id}/nights` | 403 NIGHT_OWNER_REQUIRED | [200][read] | Владелец своей стартовой стоянки, действующая политика ночлега |
| `GET /v1/world/nodes/{id}/obligations` | 403 FINANCE_OWNER_REQUIRED | [200][read] | Владелец участка со счётом, допускается пустой список |
| `POST /v1/world/nodes/{id}/order-cancel` | 422 INVALID_ID | — | Управляющий поселения, незавершённый заказ с остатком |
| `POST /v1/world/nodes/{id}/order-cancel-preview` | 422 INVALID_ID | — | Управляющий поселения, незавершённый заказ с остатком |
| `POST /v1/world/nodes/{id}/order-deliver` | 422 INVALID_ID | — | Исполнитель, открытый заказ, квота, партия со своего склада и узел получения оплаты |
| `POST /v1/world/nodes/{id}/order-deliver-preview` | 422 INVALID_ID | — | Исполнитель, открытый заказ, квота, партия со своего склада и узел получения оплаты |
| `GET /v1/world/nodes/{id}/order-items` | 409 ORDER_SETTLEMENT_UNAVAILABLE | [200][read] | Участник, поселение с доступным справочником материалов |
| `POST /v1/world/nodes/{id}/order-publish` | 422 INVALID_ID | — | Управляющий поселения, разрешённый товар, количество, квота, цена, резерв бюджета |
| `POST /v1/world/nodes/{id}/order-publish-preview` | 422 INVALID_ID | — | Управляющий поселения, разрешённый товар, количество, квота, цена, резерв бюджета |
| `GET /v1/world/nodes/{id}/order-stock` | 422 INVALID_ID | [200][read] | Участник, поселение, доступный материал и item_id |
| `GET /v1/world/nodes/{id}/orders` | 409 ORDER_SETTLEMENT_UNAVAILABLE | [200][read] | Участник, поселение со стартовой стоянкой |
| `POST /v1/world/nodes/{id}/pay` | 422 INVALID_ID | — | Владелец, открытое обязательство и средства на схеме до автоматического расчёта |
| `POST /v1/world/nodes/{id}/pay-preview` | 422 INVALID_ID | — | Владелец, открытое обязательство и средства на схеме до автоматического расчёта |
| `GET /v1/world/nodes/{id}/premises` | 409 PREMISES_PLACE_UNAVAILABLE | [200][read] | Владелец участка в открытом поселении |
| `POST /v1/world/nodes/{id}/premises-buy` | 422 INVALID_ID | — | Покупатель со стоянкой, актуальное предложение помещения, место и средства |
| `POST /v1/world/nodes/{id}/premises-buy-preview` | 422 INVALID_ID | — | Покупатель со стоянкой, актуальное предложение помещения, место и средства |
| `POST /v1/world/nodes/{id}/premises-publish` | 422 INVALID_PREMISES | — | Управляющий поселения, шаблон помещения, площадь и цена |
| `POST /v1/world/nodes/{id}/premises-publish-preview` | 422 INVALID_PREMISES | — | Управляющий поселения, шаблон помещения, площадь и цена |
| `POST /v1/world/nodes/{id}/premises-withdraw` | 422 INVALID_ID | — | Управляющий поселения, действующее предложение помещения |
| `POST /v1/world/nodes/{id}/premises-withdraw-preview` | 422 INVALID_ID | — | Управляющий поселения, действующее предложение помещения |
| `POST /v1/world/nodes/{id}/presence` | 422 INVALID_COMMAND | — | Игрок с персонажем, доступная цель, текущая revision и heartbeat=false |
| `POST /v1/world/nodes/{id}/repair-contract` | 422 INVALID_ID | — | Подписант с доступом, здание и актуальные условия договора ремонта |
| `POST /v1/world/nodes/{id}/repair-contract-preview` | 422 INVALID_ID | — | Подписант с доступом, здание и актуальные условия договора ремонта |
| `GET /v1/world/nodes/{id}/repair-contracts` | 403 BUILDING_OWNER_REQUIRED | [200][read] | Владелец здания, список договоров может быть пустым |
| `GET /v1/world/nodes/{id}/shelter` | 403 SHELTER_SITE_REQUIRED | [200][read] | Участник со своей стартовой стоянкой и доступным состоянием шалаша |
| `POST /v1/world/nodes/{id}/shelter-claim` | 422 INVALID_COMMAND | — | Участник, стартовая стоянка и ещё не полученный шалаш |
| `POST /v1/world/nodes/{id}/shelter-claim-preview` | 422 INVALID_COMMAND | — | Участник, стартовая стоянка и ещё не полученный шалаш |
| `POST /v1/world/nodes/{id}/shelter-deploy` | 422 INVALID_COMMAND | — | Владелец, складной шалаш в инвентаре и место на участке |
| `POST /v1/world/nodes/{id}/shelter-deploy-preview` | 422 INVALID_COMMAND | — | Владелец, складной шалаш в инвентаре и место на участке |
| `POST /v1/world/nodes/{id}/shelter-fold` | 422 INVALID_COMMAND | — | Владелец, установленный свободный шалаш и место в инвентаре |
| `POST /v1/world/nodes/{id}/shelter-fold-preview` | 422 INVALID_COMMAND | — | Владелец, установленный свободный шалаш и место в инвентаре |
| `POST /v1/world/nodes/{id}/shelter-leave` | 422 INVALID_COMMAND | — | Владелец, действующий ночлег в шалаше |
| `POST /v1/world/nodes/{id}/shelter-leave-preview` | 422 INVALID_COMMAND | — | Владелец, действующий ночлег в шалаше |
| `POST /v1/world/nodes/{id}/shelter-lodge` | 422 INVALID_COMMAND | — | Владелец, установленный исправный шалаш без назначения |
| `POST /v1/world/nodes/{id}/shelter-lodge-preview` | 422 INVALID_COMMAND | — | Владелец, установленный исправный шалаш без назначения |
| `POST /v1/world/nodes/{id}/shelter-repair` | 422 INVALID_COMMAND | — | Владелец, изношенный шалаш, необходимые материалы |
| `POST /v1/world/nodes/{id}/shelter-repair-preview` | 422 INVALID_COMMAND | — | Владелец, изношенный шалаш, необходимые материалы |
| `POST /v1/world/nodes/{id}/supplies-gather` | 422 INVALID_COMMAND | — | Участник, доступная стоянка, дневная квота и место в хранилище |
| `POST /v1/world/nodes/{id}/supplies-gather-preview` | 403 CAMPSITE_OWNER_REQUIRED | — | Участник, доступная стоянка, дневная квота и место в хранилище |
| `POST /v1/world/nodes/{id}/supplies-starter` | 422 INVALID_COMMAND | — | Новый участник, своя стоянка и ещё не выданный стартовый набор |
| `POST /v1/world/nodes/{id}/supplies-starter-preview` | 403 CAMPSITE_OWNER_REQUIRED | — | Новый участник, своя стоянка и ещё не выданный стартовый набор |
| `GET /v1/world/nodes/{id}/treasury-receipts` | 403 FINANCE_OWNER_REQUIRED | [200][read] | Владелец объекта с доступом к казне |
| `GET /v1/world/nodes/{id}/warehouse` | 403 STORAGE_FORBIDDEN | — | Владелец здания, действующий stockpile:building с политикой склада и финансовым узлом |
| `POST /v1/world/nodes/{id}/warehouse-expand` | 422 INVALID_COMMAND | — | Владелец здания, действующий склад, политика расширения и средства |
| `POST /v1/world/nodes/{id}/warehouse-expand-preview` | 403 STORAGE_FORBIDDEN | — | Владелец здания, действующий склад, политика расширения и средства |
| `POST /v1/world/notification-preferences` | 422 INVALID_NOTIFICATION_PREFERENCE | [200][notice] | Участник, тип события, канал, флаг и актуальная ревизия |
| `POST /v1/world/notifications/{id}/read` | 404 NOTIFICATION_NOT_FOUND | [200][notice] | Получатель, ID своего непрочитанного уведомления |
| `GET /v1/world/objects/{id}/budget` | 403 OWNER_REQUIRED | [200][read] | Владелец, узел с бюджетом и резервом |
| `POST /v1/world/objects/{id}/budget` | 422 INVALID_AMOUNT | — | Участник с кредитами, доступный счёт объекта, amount строкой |
| `GET /v1/world/objects/{id}/gather` | 403 OWNER_REQUIRED | [200][read] | Участник, доступное место сбора с дневной квотой |
| `POST /v1/world/objects/{id}/gather` | 422 INVALID_REQUEST_KEY | — | Участник у источника, дневной остаток и свободное место |
| `GET /v1/world/objects/{id}/mining` | 422 MINING_UNAVAILABLE | — | Работник, активный добывающий объект, настроенный ресурс и склад |
| `POST /v1/world/objects/{id}/mining/heartbeat` | 422 INVALID_REQUEST_KEY | — | Работник на объекте с действующей сменой, прошедшее время добычи |
| `POST /v1/world/objects/{id}/mining/settings` | 422 INVALID_EMPLOYMENT | — | Владелец добывающего объекта, enabled, reward_cr, допустимый склад и число мест |
| `POST /v1/world/objects/{id}/mining/start` | 422 INVALID_REQUEST_KEY | — | Работник на месте, открытая вакансия, инструмент, доступные ресурс и мини-склад |
| `POST /v1/world/objects/{id}/mining/stop` | 422 INVALID_REQUEST_KEY | — | Работник с незавершённой сменой добычи на этом объекте |
| `POST /v1/world/objects/{id}/rename` | 422 INVALID_EXPECTED_NAME | [200][rename] | Владелец хранилища, старое и новое имя |
| `POST /v1/world/objects/{id}/repair` | 422 INVALID_REQUEST_KEY | — | Владелец повреждённого объекта, материалы и отсутствие активного ремонта |
| `POST /v1/world/objects/{id}/starter-reserve` | 422 INVALID_STARTER_RESERVE | — | Владелец узла выплат, payout_cr и add_amount_cr строками, доступные средства |
| `POST /v1/world/onboarding/join` | 422 INVALID_COMMAND | — | Игрок без стартовой стоянки, доступное поселение и место |
| `POST /v1/world/onboarding/preview` | 422 INVALID_ID | — | Игрок без стартовой стоянки, доступное поселение и место |
| `POST /v1/world/professions/{id}/enroll` | 422 INVALID_COMMAND | — | Участник, доступная опубликованная профессия без записи |
| `POST /v1/world/professions/{id}/enroll-preview` | 404 PROFESSION_UNAVAILABLE | — | Участник, доступная опубликованная профессия без записи |
| `POST /v1/world/professions/{id}/level-up` | 422 INVALID_COMMAND | — | Участник, изученная профессия с нужным опытом и выполненными требованиями |
| `POST /v1/world/professions/{id}/level-up-preview` | 404 PROFESSION_UNAVAILABLE | — | Участник, изученная профессия с нужным опытом и выполненными требованиями |
| `POST /v1/world/professions/publish` | 422 INVALID_PROFESSION | — | Администратор, код профессии, требования и ревизия правил |
| `POST /v1/world/professions/publish-preview` | 422 INVALID_PROFESSION | — | Администратор, код профессии, требования и ревизия правил |
| `POST /v1/world/start` | 422 INVALID_ID | — | Новичок без стоянки, city_id открытого города и место для заселения |
| `POST /v1/world/storage/chest-repair` | 422 INVALID_ID | — | Владелец, повреждённый сундук и ремонтные материалы |
| `POST /v1/world/storage/chest-repair-preview` | 422 INVALID_ID | — | Владелец, повреждённый сундук и ремонтные материалы |
| `POST /v1/world/storage/recover` | 422 INVALID_ID | — | Участник, доступный остаток для восстановления и место в приёмнике |
| `POST /v1/world/storage/recovery-preview` | 422 INVALID_ID | — | Участник, доступный остаток для восстановления и место в приёмнике |
| `POST /v1/world/storage/transfer` | 422 INVALID_ID | — | Участник с доступом к источнику и приёмнику, занятый слот, количество и свободная ёмкость |
| `POST /v1/world/storage/transfer-preview` | 422 INVALID_ID | — | Участник с доступом к источнику и приёмнику, занятый слот, количество и свободная ёмкость |
| `GET /v1/world/templates` | 422 INVALID_ID | [200][read] | Участник, parent_id доступной стоянки, catalog=1 |
| `GET /v1/world/workspace` | 422 INVALID_ID | [200][read] | Участник, node_id своей стоянки с рецептами и хранилищем |
| `POST /v1/world/workspace/craft` | 422 INVALID_ID | — | Мастер у рабочего места, рецепт, действующие инструменты, входные материалы и место для результата |
| `POST /v1/world/workspace/preview` | 422 INVALID_ID | — | Мастер у рабочего места, рецепт, действующие инструменты, входные материалы и место для результата |

[read]: ../../yii2/tests/release/world-read-api-cases.php
[node]: ../../yii2/tests/release/world-node-api-cases.php
[world]: ../../yii2/tests/release/world-api-cases.php
[rename]: ../../yii2/tests/release/object-rename-api-cases.php
[notice]: ../../yii2/tests/release/notification-api-cases.php
[craft]: ../../yii2/tests/release/classic-craft.php
[negative]: ../../yii2/tests/release/fixtures/api-response-cases.tsv
[catalog]: ../../yii2/tests/release/fixtures/api-operations.tsv
[unit]: ../../yii2/tests/unit/list-page-test.php
[http]: ../../deploy/tests/api-http.py
[demolition]: https://github.com/fedornabilkin/ablaki-front/blob/5cc9383fd68a6a7fa500837eed57609a6ee380ba/project/src/services/api/worldDemolition.ts
[wear]: https://github.com/fedornabilkin/ablaki-front/blob/5cc9383fd68a6a7fa500837eed57609a6ee380ba/project/src/services/api/worldEquipmentWear.ts
[crops]: https://github.com/fedornabilkin/ablaki-front/blob/5cc9383fd68a6a7fa500837eed57609a6ee380ba/project/src/services/api/worldCultivation.ts
[spa]: https://github.com/fedornabilkin/ablaki-front/blob/5cc9383fd68a6a7fa500837eed57609a6ee380ba/project/src/services/api/world.ts
[simple]: https://github.com/fedornabilkin/ablaki-front/blob/5cc9383fd68a6a7fa500837eed57609a6ee380ba/project/src/services/api/simpleWorld.ts
[legacy]: https://github.com/fedornabilkin/ablaki-front/blob/5cc9383fd68a6a7fa500837eed57609a6ee380ba/project/src/services/api/classicCraft.ts
[inbox]: https://github.com/fedornabilkin/ablaki-front/blob/5cc9383fd68a6a7fa500837eed57609a6ee380ba/project/src/services/api/notificationCenter.ts
