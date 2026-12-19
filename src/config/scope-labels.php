<?php

/**
 * Display names of scopes for the consent screen and the profile.
 *
 * Presentation only: a scope is validated and granted by the resources
 * registered in `oauth2Server.resources`, never by this list. A scope that is
 * not listed is shown by its technical name. A consumer package or a site
 * adds or replaces names through `oauth2Server.scopeLabels`.
 *
 * Key — the scope without its last part (the action): `cms.content.read` and
 * `cms.content.write` are both described by `cms.content`.
 */
return [
    'cms.site'                   => ['group' => 'Сайт', 'title' => 'Карточка сайта и домены'],
    'cms.site_contact'           => ['group' => 'Сайт', 'title' => 'Контакты сайта'],
    'cms.theme'                  => ['group' => 'Сайт', 'title' => 'Оформление и шаблоны'],
    'cms.settings'               => ['group' => 'Сайт', 'title' => 'Настройки сайта'],
    'cms.tree'                   => ['group' => 'Сайт', 'title' => 'Разделы сайта'],
    'cms.content'                => ['group' => 'Сайт', 'title' => 'Страницы и публикации'],
    'cms.storage'                => ['group' => 'Сайт', 'title' => 'Файлы и изображения'],
    'cms.form'                   => ['group' => 'Сайт', 'title' => 'Формы'],
    'cms.form_send'              => ['group' => 'Сайт', 'title' => 'Заявки с форм'],

    'cms.company'                => ['group' => 'Клиенты и работа', 'title' => 'Клиенты (компании и люди)'],
    'cms.company_reference'      => ['group' => 'Клиенты и работа', 'title' => 'Справочники клиентов'],
    'cms.deal'                   => ['group' => 'Клиенты и работа', 'title' => 'Сделки и услуги'],
    'cms.deal_reference'         => ['group' => 'Клиенты и работа', 'title' => 'Справочники сделок и услуг'],
    'cms.contractor'             => ['group' => 'Клиенты и работа', 'title' => 'Реквизиты'],
    'cms.project'                => ['group' => 'Клиенты и работа', 'title' => 'Проекты'],
    'cms.task'                   => ['group' => 'Клиенты и работа', 'title' => 'Задачи'],
    'cms.worktime'               => ['group' => 'Клиенты и работа', 'title' => 'Рабочее время'],
    'cms.activity'               => ['group' => 'Клиенты и работа', 'title' => 'Лента событий и комментарии'],
    'cms.saved_filter'           => ['group' => 'Клиенты и работа', 'title' => 'Сохранённые фильтры'],
    'cms.user'                   => ['group' => 'Клиенты и работа', 'title' => 'Пользователи и сотрудники'],
    'cms.finance'                => ['group' => 'Клиенты и работа', 'title' => 'Счета, платежи и документы'],

    'cms.communication'          => ['group' => 'Общение с клиентами', 'title' => 'Звонки, сообщения, почта и чаты'],
    'cms.proposal'               => ['group' => 'Общение с клиентами', 'title' => 'Коммерческие предложения'],

    'cms.shop.product'           => ['group' => 'Магазин', 'title' => 'Товары'],
    'cms.shop.order'             => ['group' => 'Магазин', 'title' => 'Заказы'],
    'cms.shop.pricing'           => ['group' => 'Магазин', 'title' => 'Цены'],
    'cms.shop.store'             => ['group' => 'Магазин', 'title' => 'Склады'],
    'cms.shop.inventory'         => ['group' => 'Магазин', 'title' => 'Остатки'],
    'cms.shop.catalog_reference' => ['group' => 'Магазин', 'title' => 'Справочники каталога'],
];
