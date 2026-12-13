<?php

/*
|--------------------------------------------------------------------------
| Peso y medidas de producto por SKU
|--------------------------------------------------------------------------
|
| Fuente del comando `php artisan productos:pesos` (usa --simular para ver
| los cambios sin aplicarlos). Por cada SKU:
|
|   grams       producto + envase, en gramos (se guarda con unidad "g").
|   dimensions  [largo, ancho, alto] en cm, producto parado con tapa o
|               gatillo (se guarda con unidad "cm"). Opcional.
|   status      estado del peso Y de las medidas:
|     - verificado:    pesado y medido. Es el único que la preparación de
|                      Envia acepta como dato real.
|     - estimado:      calculado del contenido del título (ml/L/g) y del
|                      envase que se ve en la foto. NO es un dato real.
|     - por_verificar: estimación con poca confianza (contenido o tamaño
|                      no visible). NO es un dato real.
|   note        de dónde sale la estimación.
|
| Mientras una variante tenga EXACTAMENTE el peso de una entrada no
| verificada, la preparación de Envia la marca como "peso estimado" y el
| pedido queda en revisión: una estimación nunca deja un pedido "listo" ni
| habilita la generación automática de guías. El comando nunca cambia el
| estado: al pesar y medir un producto, captura los datos reales en el
| panel (Producto → Envío) y usa "Marcar peso y medidas como verificados";
| también se puede cambiar aquí y poner 'verificado' a mano.
|
| Estimaciones del 13/12/2026 a partir del título y la foto de cada
| producto (sin báscula: ±5–10 % en botellas, ±30 % en clay bar, guante y
| microfibra).
|
*/

return [

    'IFX-AXID-1L' => ['grams' => 1110, 'dimensions' => [8, 8, 27], 'status' => 'estimado', 'note' => 'botella redonda transparente 1 L'],
    'IFX-GLASS-125' => ['grams' => 160, 'dimensions' => [4.5, 4.5, 13], 'status' => 'estimado', 'note' => 'botella con tapa abatible 125 ml'],
    'IFX-BR1-500ML' => ['grams' => 550, 'dimensions' => [7, 7, 20], 'status' => 'estimado', 'note' => 'botella redonda negra 500 ml'],
    'IFX-SHINY-250' => ['grams' => 290, 'dimensions' => [5.5, 5.5, 17], 'status' => 'estimado', 'note' => 'botella transparente 250 ml'],
    'IFX-VRT-473' => ['grams' => 520, 'dimensions' => [7, 7, 20], 'status' => 'estimado', 'note' => 'cilindro 473 ml (16 oz) con tapa de disco'],
    'IFX-BLACK-1L' => ['grams' => 1060, 'dimensions' => [9, 9, 24], 'status' => 'estimado', 'note' => 'botella redonda 1 L'],
    'IFX-CLAY-BAR' => ['grams' => 180, 'dimensions' => [10, 10, 7], 'status' => 'por_verificar', 'note' => 'bote de plástico con barra (sin lubricante); peso de la barra desconocido'],
    'IFX-CERA-SIL-200' => ['grams' => 280, 'dimensions' => [9.5, 9.5, 5], 'status' => 'estimado', 'note' => 'lata metálica 200 g'],
    'IFX-CERA-GRF-200' => ['grams' => 280, 'dimensions' => [9.5, 9.5, 5], 'status' => 'estimado', 'note' => 'lata metálica 200 g'],
    'IFX-NANO-500' => ['grams' => 550, 'dimensions' => [7, 7, 20], 'status' => 'estimado', 'note' => 'botella redonda 500 ml'],
    'IFX-HEAVY-500' => ['grams' => 660, 'dimensions' => [9, 5.5, 20], 'status' => 'estimado', 'note' => 'botella ovalada de plástico blanco 500 ml, pulimento denso'],
    'IFX-SUPER-500' => ['grams' => 660, 'dimensions' => [9, 5.5, 20], 'status' => 'estimado', 'note' => 'botella ovalada de plástico blanco 500 ml, pulimento denso'],
    'IFX-GLOSS-500' => ['grams' => 600, 'dimensions' => [9, 5.5, 20], 'status' => 'estimado', 'note' => 'botella ovalada de plástico blanco 500 ml'],
    'IFX-FOAM-1L' => ['grams' => 1090, 'dimensions' => [8, 8, 27], 'status' => 'estimado', 'note' => 'botella redonda transparente 1 L'],
    'IFX-ARMOR-50' => ['grams' => 150, 'dimensions' => [4, 4, 10], 'status' => 'estimado', 'note' => 'gotero de vidrio 50 ml, sin caja'],
    'IFX-POWER-1L' => ['grams' => 1120, 'dimensions' => [8.5, 8.5, 25], 'status' => 'estimado', 'note' => 'botella de plástico blanco 1 L'],
    'IFX-MAPC-1L' => ['grams' => 1090, 'dimensions' => [8.5, 8.5, 25], 'status' => 'estimado', 'note' => 'botella de plástico blanco 1 L'],
    'IFX-CLAYLUB-500' => ['grams' => 560, 'dimensions' => [11, 7, 25], 'status' => 'estimado', 'note' => 'atomizador 500 ml'],
    'IFX-GRF-COAT-30' => ['grams' => 100, 'dimensions' => [3.5, 3.5, 9], 'status' => 'estimado', 'note' => 'gotero de vidrio 30 ml'],
    'IFX-CLAY-MITT' => ['grams' => 150, 'dimensions' => [24, 16, 3], 'status' => 'por_verificar', 'note' => 'guante, sin dato de tamaño'],
    'IFX-MICROFIBRA' => ['grams' => 60, 'dimensions' => [20, 20, 4], 'status' => 'por_verificar', 'note' => 'toalla doblada; depende del tamaño y gramaje'],
    'AK-POLIMERO-500' => ['grams' => 570, 'dimensions' => [8.5, 8.5, 15], 'status' => 'estimado', 'note' => 'lata metálica 500 ml'],
    'ZACS-REZET-500' => ['grams' => 520, 'dimensions' => [11, 7, 25], 'status' => 'estimado', 'note' => 'atomizador 500 ml, líquido ligero'],
    'VNX-HIDRACOURO-500' => ['grams' => 560, 'dimensions' => [7, 7, 23], 'status' => 'estimado', 'note' => 'botella con dosificador 500 ml'],
    'VNX-HIGICOURO' => ['grams' => 560, 'dimensions' => [11, 7, 26], 'status' => 'por_verificar', 'note' => 'atomizador de unos 500 ml; el título no dice la presentación'],
    'VNX-IZER' => ['grams' => 580, 'dimensions' => [11, 7, 26], 'status' => 'por_verificar', 'note' => 'atomizador de unos 500 ml; el título no dice la presentación'],

];
