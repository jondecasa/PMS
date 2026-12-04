<?php

/*
| Ventas: la portada del dominio central (landing) y su formulario de demo.
*/
return [
    // Adónde llegan las peticiones de demo de la portada.
    'email' => env('SALES_EMAIL', env('MAIL_FROM_ADDRESS')),
];
