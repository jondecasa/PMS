# Esquemas oficiales de Verifactu

Descargados de la AEAT (versión 1.0, la de la «Descripción del servicio web», v1.0.3):
`https://www2.agenciatributaria.gob.es/static_files/common/internet/dep/aplicaciones/es/aeat/tikeV1.0/cont/ws/`

- `SuministroInformacion.xsd`: tipos comunes (RegistroAlta, RegistroAnulacion, Cabecera…).
- `SuministroLR.xsd`: la petición `RegFactuSistemaFacturacion` (hasta 1000 registros).
- `RespuestaSuministro.xsd`: la respuesta `RespuestaRegFactuSistemaFacturacion`.
- `xmldsig-core-schema.xsd`: el de firma XML del W3C, que importa `SuministroInformacion.xsd`.

Único cambio: en `SuministroInformacion.xsd` el `schemaLocation` de xmldsig apunta a la copia local, para validar sin conexión. Los tests validan cada petición contra estos esquemas (`tests/Feature/VerifactuSendTest.php`).
