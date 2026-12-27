---
title: Початок роботи
sidebar_label: Початок роботи
sidebar_position: 2
---

## Вимоги
- Evolution CMS **3.2.0+**
- PHP **8.2+**
- Composer **2.2+**
- Одна з: **MySQL 8.0+** / **MariaDB 10.5+** / **PostgreSQL 10+** / **SQLite 3.25+**

## Де знайти модуль
Менеджер → **Інструменти → Мультисайт**. Ви побачите вкладку для налаштування.

## Встановлення пакета за допомогою artisan

Перейдіть до директорії /core/

```console
cd core
```

```console
composer update
```

Перед встановленням із командного рядка вкажіть адресу основного сайту в `core/custom/.env`, наприклад `EVO_SITE_URL=https://main.example.com/`.

Якщо міграція не зможе визначити адресу сайту, вона залишить поле домену для `default` порожнім, а запис неактивним. Ви зможете увійти в Менеджер. Відкрийте **Інструменти → Мультисайт**, введіть для `default` основний домен без протоколу (наприклад, `main.example.com`) і збережіть налаштування. Так само можна замінити старе значення `localhost`. Зміна `EVO_SITE_URL` після встановлення не оновлює наявні записи.

Виконайте команди php artisan

```console
php artisan package:installrequire seiger/smultisite "*"
```

```console
php artisan vendor:publish --tag="sMultitisite"
```

```console
php artisan migrate
```

## Доступні значення

```php
$currentDomainKey = evo()->getConfig('site_key');
$currentDomainName = evo()->getConfig('site_name');
$currentDomainHomePage = evo()->getConfig('site_start');
$currentDomainNotFoundPage = evo()->getConfig('error_page');
$currentDomainUnauthorizedPage = evo()->getConfig('неавторизована_сторінка');
$currentDomainTimezone = evo()->getConfig('domain_timezone');
```

## Часовий пояс сайту

Кожен сайт, окрім `default`, може мати власний часовий пояс (**Інструменти → Мультисайт**). Сайт без нього використовує часовий пояс системи (`site_timezone`), як і `default` завжди.

```php
$zone = sMultisite::timezone();          // поточний сайт
$zone = sMultisite::timezone('example'); // сайт за його ключем, також із консолі
```

Модуль лише повідомляє часовий пояс. Він не змінює `site_timezone` чи часовий пояс PHP, оскільки всі сайти мають спільну базу даних і збережений у ній місцевий час повинен зберігати одне значення. Щоб показати момент часу в часовому поясі сайту:

```php
(new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone(sMultisite::timezone()))->format('Y-m-d H:i');
```

## Конфігурація у фронтенді

Показати всі домени у макеті Blade:

```php
@foreach(sMultitisite::domains() as $domain)
    <a href="{{$domain['link']}}" class="@if($domain['is_current']) active @endif">
        <img src="/img/logo-{{$domain['key']}}.svg" alt="" />
        <span>{{$domain['site_name']}}<span>
    </a>
@endforeach
```

Цей метод ```sMultitisite::domains()``` повертає список активних доменів у вигляді масиву:

```php
array:2 [▼
    "default" => array:5 [▼
        "key" => "default"
        "link" => "https://default.example.com"
        "site_name" => "Default Example Website"
        "is_current" => true
        "timezone" => "Europe/Kyiv"
    ]
    "example" => array:5 [▼
        "key" => "example"
        "link" => "https://example.example.com"
        "site_name" => "Example Example Website"
        "is_current" => false
        "timezone" => "America/Chicago"
    ]
]
```

Більше прикладів на сторінці **[Використання в Blade](./use-in-blade.md)**.

## Додатково

Якщо ви напишете власний код, який може інтегруватися з плагіном sMultisite, ви можете перевірити наявність цього модуля в системі через змінну конфігурації.

```php
if (evo()->getConfig('check_sMultisite', false)) {
// Ваш код
}
```

Якщо плагін встановлено, результат ```evo()->getConfig('check_sMultisite', false)``` завжди буде ```true```. В іншому випадку ви отримаєте ```false``` значення.
