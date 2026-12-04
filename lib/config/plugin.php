<?php

return [
    'name' => 'TaskConnect',
    'description' => 'Открывает API задач Webasyst для внешних интеграций.',
    'version' => '2.0.0',
    'custom_settings' => true,
    'handlers' => ['backend_tasks' => 'backendTasks'],
];
