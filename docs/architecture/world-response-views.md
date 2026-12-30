# Общие поля API мира, этапы B и C

[План](../plan/done/2026-12-13-world-api-responses.md) · [Реестр](../reports/2026-12-13-world-api-audit.md)

Домашний экран и навигация используют [дерево версии 2](simple-world-api.md). В таблицах перечислены общие поля представлений. Поля через запятую имеют один тип и одинаковые правила доступа. Знак `?` означает допустимый JSON null. Поля другого представления отсутствуют целиком. Время в секундах Unix, длительности в секундах, деньги в Cr с четырьмя десятичными знаками. Сервис сначала проверяет доступ и выбирает строки, затем передаёт готовые значения сборщику. Он не загружает связи.

## Объекты и участники

| Где и поле | Тип и единицы | Кому видно | Сборщик |
| --- | --- | --- | --- |
| Карточка id, root_id | int, ID | Читатель узла | NodeCardView::identity |
| parent_id | int?, ID родителя размещения, null у корня | Читатель узла | NodeCardView::identity |
| type, name, label | string, подпись старой купленной комнаты может отличаться от имени | Читатель узла | NodeCardView::identity |
| code | string? | Читатель узла | NodeCardView::identity |
| status, visibility | string | Читатель узла | WorldQuery |
| revision | int, версия | Читатель узла | WorldQuery |
| coordinates.x, coordinates.y | int, клетки родителя | Читатель узла | NodeCardView::geometry |
| footprint | массив точек x, y или null для одной клетки | Читатель узла | NodeCardView::geometry |
| map.width, map.height, map.x, map.y | int, размер и начало карты узла | Читатель узла | NodeCardView::bounds |
| map.cells[].x, map.cells[].y, map.cells[].state | int, int, string | Читатель карты выбранного узла | WorldQuery::mapDetails, NodeCardView::cell |
| owner.id, owner.user | int? и объект? | Читатель узла при наличии владельца и профиля | WorldQuery, PublicProfile |
| owner.owned_by_me, owner.has_finances | bool, каждый признак отдельно | Читатель узла | WorldQuery |
| permissions.manage, permissions.storage, permissions.administer | bool | Для запрашивающего игрока | WorldAccessPolicy и WorldQuery |
| details.condition, details.max_condition, details.repair_active | int, int, bool | Читатель узла | NodeDetailsView, BuildStrength |
| details.area, details.exposure_class | int?, площадь и string?, класс среды | Управляющий | NodeDetailsView |
| details.settings_json | string JSON, если доступно | Управляющий | NodeDetailsView |
| details.last_build_id | int, последний проект с участием читателя | Владелец проекта или его помощник, включая завершившего работу | WorldQuery, NodeDetailsView |
| details.production_enabled, details.field_kitchen, details.storage_capacity | bool, bool, int | Читатель узла | NodeDetailsView |
| campsite.node, campsite.actions | Карточка с общими действиями и отдельный список команд стартовой стоянки | Владелец действующей стартовой стоянки | WorldCampsite, WorldQuery |
| Присутствие items[].node_id, items[].count | int, ID и число персонажей | Доступная ветвь с учётом видимости | WorldPresence |
| current.node_id, current.node_name | int?, string? | Своя позиция, имя только для видимой цели | WorldReference, WorldPresence и WorldAccessPolicy |
| current.revision, ttl | int, версия и секунды обновления | Запрашивающий игрок | WorldPresence |
| view=users, items[].id, items[].username | int, ID и string | Участник с доступом к ветви | PublicProfile |
| Профиль владельца дополнительно is_online | bool | Публичный профиль | PublicProfile |
| Членство world_id, starter_site_id | int, ID мира и int?, ID стоянки | Только своё | WorldOnboarding и WorldReference |
| joined, join_available | bool | Только своё | WorldOnboarding и WorldReference |
| joined_at, grace_until | int?, время | Только своё | WorldOnboarding и WorldReference |

В `objects`, `objects/{id}` и `start.node` используется [компактная карточка Node](simple-world-api.md#чтение). Поля и их порядок определены в `NodeCardView::OBJECT_FIELDS`. Список игрока применяет тот же набор при выборке и сохраняет штатные `_links` и `_meta` Yii. Доступ определяет `Node::visibleTo`. Для своего стартового объекта `Membership::starterObject()` возвращает карточку и во время стройки. Без членства или после архивации поле `node` равно null.

В `objects/{id}` тип называется `node_type`, координаты лежат в `position_x` и `position_y`. В дереве навигации версия и состояние принадлежат самой карточке, позиция находится в `coordinates`. У корня и карточек без позиции возможны пустые координаты. Краткая ссылка никогда не заменяет полную карточку. Для перехода имя пункта назначения может отсутствовать независимо от ID. Истечение TTL не удаляет из списка персонажа, который остался в объекте после выхода.

## Вложенные данные

| Где и поле | Тип и единицы | Кому видно | Сборщик |
| --- | --- | --- | --- |
| amount или budget, reserved, available | string, Cr | Владелец доступного счёта | AccountBalanceView |
| balances, budget_tree | объект? | Владелец, дерево по запросу | NodeEconomy и BudgetViewVisitor |
| can_receive, other_recipients | bool у узла и массив внешних адресатов у ответа | Доступные владельцу назначения | BudgetViewVisitor и BudgetTree |
| totals, reconciliation.*.ledger_balance | объект итогов и string, Cr | Владелец отчёта | NodeFinanceReport, ReportAmount |
| Шаблон id, hierarchy_level, build_seconds | int, ID, уровень и реальные секунды | Читатель каталога родителя | NodeTemplate::catalogAttributes, TemplateApiController |
| code, kind, name | string | Читатель каталога | NodeTemplate |
| enabled, player_buildable | int, флаги 0 и 1 | Читатель каталога | NodeTemplate |
| materials_json, defaults_json | string, JSON | Читатель каталога | NodeTemplate |
| description, material_summary, unavailable_reason | string | Читатель каталога | TemplateApiController |
| economy, minimum_labor_budget | объект? и string, Cr | Читатель каталога | EconomyConstruction и NodeTemplate |
| world_time_rate, world_build_seconds | int, множитель и секунды мира | Читатель каталога | WorldTime и NodeTemplate |
| builder_elixir_used, available, compatible | bool | Для выбранной ноды и текущего игрока | TemplateApiController |
| Стройка id, node_id, parent_id, owner_user_id | int, разные ID | Допущенный к проекту | Build::fields |
| required_seconds, worked_seconds, labor_budget | int, int, string в Cr | Допущенный к проекту | Build::fields |
| work | массив записей о работе | Только разрешённое детальное чтение | Build::presentation |
| supported, writable, available | bool | Читатель соответствующей функции | Сервис объекта и NodeStateView |
| reasons | массив строк или объектов code и message | Читатель действия | Сервис объекта, вид причины сохраняется |
| item_id, inventory_id, quantity | int, ID ресурса, ID партии, единицы | Читатель каталога или разрешённой партии | Сервис ресурсов и ResourceView |
| Назначение id, name, kind | int, ID склада и две строки | Только разрешённые склады | WorldStorage, ExtractionStorage и ResourceView |
| Цена урожая price, заказа unit_price | string? и string, Cr за единицу | Покупатель и читатель заказов | ResourceView |
| prices.buy_cr, prices.sell_cr | string, Cr за единицу | Посетитель рынка | MarketPricing |
| lodging.assigned_at, lodging.protects_now | int, время и bool при наличии ночлега | Своё назначение | NodeStateView |
| settlement_id, settlement_name | int, ID поселения и string | Допущенный к участку | WorldReference |
| health.hp, health.max_hp, health.revision | int, очки и версия | Только свой персонаж | WorldFood |
| progression.craft, progression.professions, progression.extraction_work | два массива и объект? | Только свой персонаж | WorldPlayerRead |
| construction.active | объект? | Только свой персонаж | WorldPlayerRead и Build |
| Событие node_id, world_id, node_name | int, int, string при наличии ссылки | Аудитория события | WorldReference, WorldActivity и AbsenceSummary |
| Уведомление id, type, title, body | int, ID и три строки | Только получатель | WorldNotificationView |
| created_at, read_at | int и int?, время | Только получатель | WorldNotificationView |
| target | string? | Получатель в центре уведомлений | NotificationCenter после проверки перехода |

### Связи и суммы в финансах

- В `economy?include=budget_tree` дерево отражает размещение. В каждом узле хранится только его собственный бюджет. Нулевой счёт сохраняет уровень. В `budget` входит резерв, в `available` он вычтен. Посетитель на клиенте считает итоги по дереву в целых десятитысячных долях Cr с помощью `BigInt`.
- Для перевода внутри дерева доступны узлы с `can_receive=true`. В `other_recipients` входят разрешённые получатели за пределами ветви без их балансов. Один ID учитывается один раз.
- Для `budget-collect-preview` и `budget-collect` сервер загружает отдельный актуальный снимок `BudgetTree` внутри каждой операции. `BudgetSourcesVisitor` выбирает доступные остатки только потомков. Число задаёт точную глубину, `first_two` объединяет первые два уровня, `all` охватывает всех потомков. Для `plan_hash` сохраняем порядок по ID счёта, ревизию и сумму после вычета резерва. Ревизии источников остаются внутри расчёта. В `expected_revisions` передаём только объект и счёт получателя.
- SPA сверяет сумму с выбранной глубиной при наличии данных дерева. Первый ID в `changed_node_ids` обозначает получателя, за ним идут источники. Возможны дополнительные изменения стартового финансирования. После потери квитанции повторяем тот же запрос с исходным ключом и расчётом.
- `finance-hierarchy` строит состав отчёта по текущим связям отчислений. `parent_node_id` здесь задаёт получателя. Фильтр и номер страницы применяются только к списку `items`. У `finance-report` область расчёта ограничена одним объектом. Страницы обоих отчётов нельзя использовать для подсчёта баланса дерева.
- При утрате доступа к счетам клиент убирает дерево, квитанцию и открытый отчёт. Ответ предыдущей сессии не восстанавливает данные.

### Хранилища и мастерская

- `WorldStorage::header` возвращает общие поля для `storages`, `storage/{id}` и `workspace.storages`. При сборке сетки SPA сверяет ID хранилища, страницы, ревизию, размещение и права. Пустые ячейки определяются по позициям после загрузки всех страниц.
- Ссылка `inner_storage_id` в партии ведёт в сундук. Обратная ссылка `container_inventory_id` указывает на ту же партию. При переносе меняется наружное хранилище, `location.node_id` показывает фактическое место. Для обхода связанных ответов компоновщик соединяет хранилища, посетитель проверяет обе стороны ссылки и учитывает каждую партию один раз.
- Мастерская получает заголовки после проверки прав. `StorageAccessPolicy` проверяет место, `output_allowed` дополнительно учитывает возможность положить результат. Изношенный сундук может быть источником, а сундук в восстановлении исключён из мастерской. Повторные запросы к БД переиспользуются в пределах одного чтения. Расчёт и подтверждение заново проверяют доступ.
- В `warehouse` здание задаёт `node_id`, хранилище задаёт `storage_id`, бюджет определяет `finance_node_id`. В `economy/storage/{id}` расширение оплачивается с личного счёта. У рюкзака стоимость рассчитывается по постоянным местам (`permanent_slots`), а доступная вместимость учитывает и временные (`active_slots`). Перед оплатой сверяем код, ID, число мест, итоговую ёмкость и точную сумму в Cr.

### Пример чтения одного счёта

При чтении одного счёта адаптер `simpleWorld.budget` получает первый объект, а `worldEconomy` читает второй из поля `balances`. Строки не преобразуются в числа с плавающей точкой.

```json
{"amount":"10.0001","reserved":"1.0000","available":"9.0001"}
```

```json
{"budget":"10.0001","reserved":"1.0000","available":"9.0001","treasury":"0.0000"}
```

У `worldPresence.loadPresenceUsers` минимальная запись имеет вид `{"id":9001,"username":"Player"}`. Карточка владельца использует эту ссылку и добавляет статус сети. Форма счётчика `{"node_id":28,"count":1}` не содержит личности. Для карточки и дерева сравниваем по ID собственные значения, исключая настройки и финансы из гостевого представления.

## Панель переноса, 30 декабря 2026

Для переключения склада используйте `GET /v1/world/storages?scope=reachable&include_storage_id=92`. Необязательный параметр принимает один положительный ID хранилища до 2147483647. Неверный формат возвращает 422. Без параметра форма ответа не меняется.

Ответ содержит прежние заголовки и `included` с первой страницей обычного `storage/{id}` только для склада из проверенного списка. Для отсутствующего, чужого, удалённого склада и рюкзака это поле равно `null`. Старая версия API пропускает поле. Тогда клиент может запросить страницу отдельно только для выбранного склада из списка. При смене склада клиент сверяет идентичность, ревизию и вместимость рюкзака, при изменении перечитывает предметы. Проверки прав, сроков, ревизий и ключа повтора при расчёте и выполнении переноса остаются обязательными.
