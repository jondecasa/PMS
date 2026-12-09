<?php

// Solo cambia dónde están las páginas: el paquete las busca en «js/pages» y aquí
// la carpeta es «js/Pages» (en Linux, donde corre el CI, importa la mayúscula).
// El resto de opciones son las del paquete.
return [
    'pages' => [
        'ensure_pages_exist' => false,
        'paths' => [resource_path('js/Pages')],
        'extensions' => ['js', 'jsx', 'svelte', 'ts', 'tsx', 'vue'],
    ],
];
