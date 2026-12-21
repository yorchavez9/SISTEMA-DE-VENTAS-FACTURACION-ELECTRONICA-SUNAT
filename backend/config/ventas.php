<?php

return [
    // ICBPER por bolsa, en soles. Desde 2023 es 0.50; cambiarlo aquí si la norma cambia.
    'icbper' => env('VENTAS_ICBPER', '0.50'),

    // Desde este total una boleta debe identificar al cliente.
    'boleta_identificar_desde' => 700,
];
