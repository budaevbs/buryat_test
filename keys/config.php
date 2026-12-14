<?php
// Файл с секретами. Не коммитить в git, не выкладывать в открытые папки.
return [

    // --- MAX ---
    'max_token'   => 'f9LHodD0cOKNM2nnkBtAgO1vh9rq-iJOoOe4jFeRQUldw-MDp-sJS_TFSmIdqHA5_9Ko2GT6lrPq9Jav5X1C',
    'max_user_id' => 214495899,          // ваш user_id из шага 1 (число, без кавычек!)

    // --- Почта (необязательно) ---
    'email_enabled' => true,
    'email_to'      => 'budmilab@mail.ru',
    'email_from'    => 'no-reply@toli.ru',   // ЯЩИК НА ДОМЕНЕ ХОСТИНГА, латиницей

    // --- Служебное ---
    'timezone'    => 'Asia/Irkutsk',
    'log_file'    => __DIR__ . '/orders.log', // журнал всех заявок
    'ca_bundle'   => '',                      // путь к сертификату, только если MAX даёт ошибку SSL
];