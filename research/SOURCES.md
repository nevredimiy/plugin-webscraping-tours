# Разведка источников (этап 0)

Дата проверки: 2026-11-28. Все запросы делались через curl с обычным браузерным User-Agent, без авторизации.
Образцы ответов лежат в подпапках `alicante/`, `torrevieja/`, `costablanca/`.

## Сводка

| Источник | Платформа | Рекомендуемый способ | Статус |
|---|---|---|---|
| alicanteturismo.com | WordPress 7.1 + MEC 7.38.2 + WPML | REST `wp/v2/mec-events` (список) + iCal одного события `?method=ical&id=ID` (детали) | ✅ работает |
| torrevieja.com | неизвестно (сервер `HTTPd`) | — | ❌ отвечает **429** на любой запрос |
| costablanca.org | Angular 17 SSR + бэкенд Drupal | Публичный JSON API `cmsapi.smartcostablanca.com/event/` | ✅ работает, HTML-парсинг не нужен |

---

## 1. alicanteturismo.com (WordPress + MEC)

- `robots.txt`: закрыт только `/wp-admin/`, ограничений частоты нет.
- Защиты (Cloudflare и т.п.) нет: nginx + Plesk, WP Rocket.
- Мультиязычность: **WPML** (ca, en, fr, de, es). Основной язык контента — испанский.

### Что проверено

| Endpoint | Результат |
|---|---|
| `/feed/?post_type=mec-events`, `/en/feed/?post_type=mec-events`, `/events/feed/` | 200, RSS с полями `mec:*` |
| `/feed/?post_type=mec-events&paged=N` | **`paged` игнорируется**: всегда одни и те же 10 ближайших вхождений |
| `/wp-json/wp/v2/mec-events?per_page=100` | 200, `X-WP-Total: 60`, все опубликованные события, включая прошедшие |
| `/wp-json/wp/v2/mec-events?lang=en` | параметр `lang` игнорируется, отдаются те же ES-записи |
| `/wp-json/wp/v2/mec_category?per_page=100` | 200, 57 категорий (id, name, slug, count) |
| `/wp-json/mec/v1/events` | 200, но пустой массив `[]` |
| `/?method=ical&id=ID` | 200, корректный iCal одного события (MEC) |
| общий iCal-фид (`?mec-ical-feed=1`) | нет (отдаётся главная страница) |
| страница события | JSON-LD `schema.org/Event` есть, но location/organizer в нём пустые |

### Поля по каналам

- **RSS** (`rss/mec`): `title`, `link` (с `?occurrence=YYYY-MM-DD`), `guid` (`?p=ID`), `description`, `content:encoded`,
  `mec:startDate`, `mec:startHour`, `mec:endDate`, `mec:endHour`, `mec:location` (у 4 из 10), `mec:category` (строка через запятую).
  Подвох: для событий на весь день в `mec:startHour` пишется локализованная строка «Evento de todo el día».
- **REST** `wp/v2/mec-events`: `id`, `date`, `modified`, `slug`, `link`, `title`, `content`, `excerpt`, `featured_media`, `mec_category` (ID).
  **Дат, времени и места нет**: мета MEC в REST не отдаётся.
- **iCal** `?method=ical&id=ID`: `DTSTART`/`DTEND` с `TZID=Europe/Madrid`, `RRULE`, `SUMMARY`, `URL`, `CATEGORIES` (названия),
  `LOCATION` (адрес), `ORGANIZER;CN=...:MAILTO:...`, `ATTACH` (картинка), `DESCRIPTION`.

### Особенности

- Много **повторяющихся событий**: например, `RRULE:FREQ=WEEKLY;BYDAY=SA` (экскурсия каждую субботу) и `BYDAY=TU,WE,TH,FR,SA,SU`.
  В iCal `DTSTART` — дата первого вхождения, а не ближайшего.
- Есть длинные события (29.11.2026 → 02.10.2027).
- В REST есть прошедшие события (с 2025-02), поэтому фильтр по датам делаем после получения iCal.

---

## 2. torrevieja.com

- `robots.txt` (шаблон от OpenX): `Crawl-delay: 60`, закрыты только служебные папки.
- `/` и `/en/events-calendar/` → **HTTP 429 с пустым телом с первого же запроса** (сервер `HTTPd`, IP 82.98.169.201).
  Это не обычное ограничение частоты (запросов было всего 2–3), скорее фильтр ботов, IP или гео.
- Обходить защиту (подменой заголовков, прокси и т.п.) я не стал.
- Что на сайте MEC, известно только из ТЗ, проверить не удалось. REST и RSS не проверены.

**Частично перекрывается** с costablanca.org: в его API есть события с `addressRegion: Torrevieja`.

---

## 3. costablanca.org (не WordPress)

- Фронтенд на Angular 17.3 с SSR (Express), контент из Drupal (`cms.smartcostablanca.com`).
- `robots.txt` нет: SPA отдаёт вместо него HTML главной.
- JavaScript **не нужен**: SSR отдаёт готовый HTML, а в `<script id="ng-state">` лежат JSON-ответы API.
  Но удобнее сразу ходить в API, его же вызывает сам фронтенд.
- Защиты нет. У API `Access-Control-Allow-Origin: *`.

### API событий

```
GET https://cmsapi.smartcostablanca.com/event/
    ?attributes=address,location,headerMedia,summary,description,category,startDate,endDate,refDestination,eventType
    &limit=15&offset=0&sort_by=%2BstartDate
    &filters={"contentGroup":"Turismo","startDate":"2026-11-28T23:59:59.000+00:00","endDate":"2026-12-28T23:59:59.000+00:00"}
    &locale=en
```

Ответ: `{ "meta": {"count":57,"limit":15,"offset":0}, "result": [ ... ] }`. Пагинация через `offset` работает.

Поля события:
- `id` (`Event:uuid`) — стабильный внешний ID; `slug` → URL `https://www.costablanca.org/{locale}/event/{slug}` (проверено, 200);
- `name`, `description` (HTML), `summary` (бывает на испанском даже при `locale=en`);
- `startDate`, `endDate` — **в UTC (`Z`)**, нужно переводить в Europe/Madrid;
- `address.addressRegion` — фактически город (`addressLocality` обычно пустой); `refDestination[0].name` — тоже город;
- `location.location.coordinates` — **`[lat, lon]`**, а не `[lon, lat]`, как принято в GeoJSON;
- `category[].text`, `eventType[].text`, `touristType[].text`, `audience[].text` — категории;
- `headerMedia[]` — картинки (по ТЗ не используем).

Язык задаётся **HTTP-заголовком `locale: en`** (параметр `&locale=en` в URL игнорируется — уточнено на этапе 3). `en` и `es` работают, `ru` откатывается на испанский.

### Особенности

- Много событий-«диапазонов» на месяцы (например, сад L'Albarda 05.02–31.12), это скорее достопримечательности, чем события.
  Понадобится фильтр по максимальной длительности или по категориям.
- Охватывает всю провинцию Аликанте, поэтому дубли с alicanteturismo и torrevieja ожидаемы.

---

## Расхождения с ТЗ и предложения

1. **RSS MEC не годится как единственный источник списка**: он отдаёт только 10 ближайших вхождений, а пагинации нет.
   Количество задаётся настройкой «Syndication feeds show the most recent» на чужом сайте, повлиять на неё мы не можем.
   **Предложение:** `MecFeedAdapter` работает так:
   - `fetchList()` — REST `wp/v2/mec-events` (ID, modified, link, title, content, категории), постранично;
   - `fetchEvent()` — `?method=ical&id=ID` (даты, время, RRULE, место, организатор);
   - RSS остаётся запасным режимом для MEC-сайтов с закрытым REST.
   Для обнаружения изменений сравниваем `modified` из REST с сохранённым значением, чтобы не запрашивать iCal заново без надобности.

2. **Повторяющиеся события (RRULE)** в ТЗ не учтены («повторы выкл.»). Варианты:
   - (a) создавать в MEC одно событие с повтором (MEC это умеет: `mec_repeat_*`); сложнее, зато честно;
   - (b) импортировать только ближайшее вхождение в пределах горизонта и обновлять его при следующем сборе;
   - (c) пропускать повторяющиеся события с пометкой в журнале.
   **Рекомендую (b) для MVP**, а (a) отложить как доработку.

3. **costablanca.org — не `HtmlAdapter`, а JSON API.** Предлагаю добавить универсальный `JsonApiAdapter`:
   URL, параметры пагинации и маппинг полей через dot-path задаются в настройках источника.
   `HtmlAdapter` с селекторами тоже оставляю, на случай будущих источников.

4. **torrevieja.com недоступен.** Варианты:
   - заказчик или ты открываете сайт из браузера в Испании или Украине; если открывается, значит, блокируется именно наш IP или бот-трафик;
   - попросить у заказчика или владельца сайта доступ или белый IP;
   - пока заменить источник: часть событий Торревьехи уже есть в API costablanca.org.
   Плагин в любом случае будет соблюдать `Crawl-delay` и выдерживать паузы между запросами к одному домену.

5. Языки источников (ES, частично EN) не мешают: текст всё равно генерирует AI по фактам.
   Для MEC-сайта с WPML язык REST не переключается, поэтому берём оригинал.
