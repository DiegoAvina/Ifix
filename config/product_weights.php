<?php

/*
|--------------------------------------------------------------------------
| Pesos de producto por SKU (gramos, producto + envase)
|--------------------------------------------------------------------------
|
| Fuente del comando `php artisan productos:pesos` (usa --simular para ver
| los cambios sin aplicarlos).
|
| Estado de cada peso:
|   - verificado:    pesado con báscula. Es el único que la preparación de
|                    Envia acepta como dato real.
|   - estimado:      calculado a partir del contenido que dice el título
|                    (ml/L/g) más un envase típico. NO es un peso real.
|   - por_verificar: estimación con poca confianza (el título no dice la
|                    presentación o el tamaño varía). NO es un peso real.
|
| Mientras una variante tenga EXACTAMENTE el peso estimado de esta lista,
| la preparación de Envia la marca como "peso estimado" y el pedido queda
| en revisión: una estimación nunca deja un pedido "listo" ni habilita la
| generación automática de guías. Al pesar un producto, cambia aquí su
| valor y su estado a 'verificado'.
|
*/

return [

    'IFX-AXID-1L' => ['grams' => 1150, 'status' => 'estimado', 'note' => '1 L + envase'],
    'IFX-GLASS-125' => ['grams' => 160, 'status' => 'estimado', 'note' => '125 ml + envase'],
    'IFX-BR1-500ML' => ['grams' => 560, 'status' => 'estimado', 'note' => '500 ml + envase'],
    'IFX-SHINY-250' => ['grams' => 290, 'status' => 'estimado', 'note' => '250 ml + envase'],
    'IFX-VRT-473' => ['grams' => 530, 'status' => 'estimado', 'note' => '473 ml + envase'],
    'IFX-BLACK-1L' => ['grams' => 1070, 'status' => 'estimado', 'note' => '1 L + envase'],
    'IFX-CLAY-BAR' => ['grams' => 450, 'status' => 'por_verificar', 'note' => 'barra + lubricante de tamaño desconocido'],
    'IFX-CERA-SIL-200' => ['grams' => 300, 'status' => 'estimado', 'note' => '200 g + frasco'],
    'IFX-CERA-GRF-200' => ['grams' => 300, 'status' => 'estimado', 'note' => '200 g + frasco'],
    'IFX-NANO-500' => ['grams' => 560, 'status' => 'estimado', 'note' => '500 ml + envase'],
    'IFX-HEAVY-500' => ['grams' => 650, 'status' => 'estimado', 'note' => '500 ml de pulimento (más denso) + envase'],
    'IFX-SUPER-500' => ['grams' => 650, 'status' => 'estimado', 'note' => '500 ml de pulimento (más denso) + envase'],
    'IFX-GLOSS-500' => ['grams' => 600, 'status' => 'estimado', 'note' => '500 ml de abrillantador + envase'],
    'IFX-FOAM-1L' => ['grams' => 1120, 'status' => 'estimado', 'note' => '1 L + envase'],
    'IFX-ARMOR-50' => ['grams' => 150, 'status' => 'estimado', 'note' => '50 ml en kit con caja'],
    'IFX-POWER-1L' => ['grams' => 1100, 'status' => 'estimado', 'note' => '1 L + envase'],
    'IFX-MAPC-1L' => ['grams' => 1080, 'status' => 'estimado', 'note' => '1 L + envase'],
    'IFX-CLAYLUB-500' => ['grams' => 560, 'status' => 'estimado', 'note' => '500 ml + envase'],
    'IFX-GRF-COAT-30' => ['grams' => 120, 'status' => 'estimado', 'note' => '30 ml en kit con caja'],
    'IFX-CLAY-MITT' => ['grams' => 150, 'status' => 'por_verificar', 'note' => 'guante, sin dato de tamaño'],
    'IFX-MICROFIBRA' => ['grams' => 60, 'status' => 'por_verificar', 'note' => 'depende del tamaño y gramaje'],
    'AK-POLIMERO-500' => ['grams' => 570, 'status' => 'estimado', 'note' => '500 ml + envase'],
    'ZACS-REZET-500' => ['grams' => 600, 'status' => 'estimado', 'note' => '500 ml de pulimento + envase'],
    'VNX-HIDRACOURO-500' => ['grams' => 560, 'status' => 'estimado', 'note' => '500 ml + envase'],
    'VNX-HIGICOURO' => ['grams' => 560, 'status' => 'por_verificar', 'note' => 'el título no dice la presentación; se supuso 500 ml'],
    'VNX-IZER' => ['grams' => 580, 'status' => 'por_verificar', 'note' => 'el título no dice la presentación; se supuso 500 ml'],

];
