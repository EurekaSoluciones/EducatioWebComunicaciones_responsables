# Pago web de ISI con Supervielle

**Recordatorio para retomar: NO ENVIAR EL EMAIL.** Generar únicamente el enlace de pago; omitir `mail` y mantener `celular` omitido (sin SMS), aunque aparezcan en ejemplos de curl o en el C# anterior. Recordar esta decisión al usuario al retomar. El webhook de pagos no implica enviar correos a las familias.

Los botones web se habilitan por `EURE_MERCADO_PAGO`, `EURE_PAGOS_TIC` y `EURE_SUPERVIELLE` (`S`/`N`), independientemente del colegio. Esto reemplaza la selección fija inicial de Supervielle para ISI. Pueden coexistir los tres. Supervielle admite además la restricción por login descrita abajo. La versión del 30 de noviembre implementa consulta e imputación por webhook mediante `SP_WEB_CobroWeb`, manteniendo el modo solo log disponible. **Antes de publicar esta versión, instalar desde docentes la tabla de publicaciones**, necesaria también para generar botones en modo solo log. Ver la guía de activación al final.

## Pruebas restringidas por login (20 de noviembre de 2026)

Esta es la guía interna del circuito. Mantener aquí configuración, operación y límites; `AGENTS.md` contiene el recordatorio para futuras intervenciones. No guardar credenciales ni tokens en documentación versionada.

Para probar sin mostrar Supervielle a las demás familias, agregar o reemplazar estas variables en el `.env` del sitio ISI:

```dotenv
EURE_SUPERVIELLE=S
EURE_SUPERVIELLE_TEST_MODE=true
EURE_SUPERVIELLE_TEST_LOGINS=29648818
EURE_SUPERVIELLE_WEBHOOK_ENABLED=true
EURE_SUPERVIELLE_WEBHOOK_LOG_ONLY=true
```

El `.env` local y el bloque local ignorado `temp/supervielle-produccion.env` se prepararon con este acceso. El servidor debe configurarse por separado; esos archivos no viajan con Git. Después de publicar el código y cambiar el `.env` en el servidor, ejecutar `php artisan config:cache`. No se necesitan migraciones ni cambios de frontend para esta restricción.

- `EURE_SUPERVIELLE=N` (o ausente) bloquea el botón y todas sus rutas, incluso para logins permitidos.
- Con `TEST_MODE=true`, se compara exactamente el campo `login` del usuario autenticado con la lista. No es el ID interno, el código de responsable ni el email. Los espacios alrededor de cada entrada se descartan; se conservan ceros iniciales y mayúsculas/minúsculas. Para varios usuarios: `EURE_SUPERVIELLE_TEST_LOGINS="29648818,otro_login"`.
- Una lista vacía bloquea a todos. El servidor verifica el permiso al preparar, abrir la confirmación y publicar, incluyendo `POST /cc/pagar`. Quitar un login también bloquea sus intentos existentes al actualizar la configuración.
- Con `TEST_MODE=false` o ausente, Supervielle queda disponible para todos los responsables autorizados si `EURE_SUPERVIELLE=S`. `.env.example` propone modo restringido y lista vacía para una nueva instalación. Para habilitar a todas las familias, cambiar explícitamente a `false` cuando se decida.
- Mercado Pago y PagosTIC conservan sus propios parámetros. La lista de logins no se envía al navegador ni cambia la autenticación, los permisos sobre alumnos o los contratos móviles.
- El webhook no requiere sesión ni consulta esta lista. Con recepción solo log responde y registra avisos, sin verificar ni imputar cobros.

**El modo de prueba restringe usuarios; no convierte la integración en un sandbox.** Las URLs y credenciales configuradas siguen determinando el ambiente del banco. Las publicaciones y los pagos pueden ser reales. Se siguen omitiendo `mail` y `celular` (sin email/SMS). Ocultar el botón o quitar un login no cancela enlaces que ya se hayan generado en el banco.

Comprobación en el sitio una vez publicado: ingresar con `29648818` y verificar botón y confirmación; ingresar con otro login y verificar que no aparezca y que sus rutas directas devuelvan 403. La publicación se realiza recién al confirmar. Para comprobar recepción manual, usar el curl de la sección de webhook y buscar el `receipt_id` en `storage/logs/supervielle-webhook-AAAA-MM-DD.log`. Esa prueba confirma recepción y escritura, no una notificación auténtica del banco ni un pago. Mantener `WEBHOOK_LOG_ONLY=true` hasta completar tablas y procedimiento.

Validación local de esta restricción: 44 pruebas y 559 comprobaciones aprobadas (Supervielle y combinaciones de medios); Pint aprobado. Incluye login exacto, ceros iniciales, lista vacía, revocación de intentos, rutas directas, otros medios, publicación simulada sin email/SMS y webhook sin sesión con lista vacía. SQLite en memoria y banco simulado/local; no hubo llamadas al banco ni despliegue.

## Recorrido

1. La familia elige un importe positivo con hasta dos decimales, sin separadores de miles.
2. Un POST autenticado prepara una confirmación con alumno, importe y vencimiento, sin llamar al banco.
3. Al confirmar se obtiene el token y se publica una deuda `Cerrada`. Se omiten `mail` y `celular`, y el banco asigna `id_publicacion`.
4. Se exige HTTP 201, un `hash` UUID y un `link_de_pago` HTTPS del host autorizado, con la ruta `/publicacion/{hash}`. Se redirige al enlace, sin dar el cobro por realizado.

El vencimiento inicial es el día siguiente en `America/Argentina/Buenos_Aires`, configurable entre 1 y 30 días. Una confirmación pendiente que llega al día de vencimiento ya no publica; hay que preparar una nueva. Un enlace ya generado puede abrirse durante su día de vencimiento.

Las referencias incluyen `cod_alumno`, `cod_responsable` y el UUID del intento. No se inventa una factura ni se ejecuta el procedimiento de barrido del C#.

## Configuración

`config/supervielle.php` lee únicamente configuración del servidor. Las credenciales se importaron al `.env` local, que no se versiona. No se entregan al navegador.

- `EURE_SUPERVIELLE=N`: oculta el botón de Supervielle y rechaza preparar, confirmar o publicar pagos mediante sus rutas web. Cambiar a `S` para habilitarlo cuando corresponda; admite minúsculas. Ausente, vacío o cualquier valor distinto de `S` queda deshabilitado. Reemplaza `EURE_SUPERVIELLE_ENABLED`, que ya no se utiliza. Las credenciales no habilitan el botón por sí solas.
- `EURE_MERCADO_PAGO` y `EURE_PAGOS_TIC`: misma convención `S`/`N`, independientes entre sí y de Supervielle. La web lee estos valores desde `config/payments.php`, compatible con caché de configuración. Sin métodos habilitados desaparece toda la sección «Pagar en línea». Los tres botones usan `POST /cc/pagar`; el servidor comprueba el parámetro del medio elegido y deriva Supervielle a su confirmación. Las rutas específicas anteriores de Supervielle se conservan. Los intentos en caché se separan por cliente.
- `EURE_SUPERVIELLE_TOKEN_URL`, `EURE_SUPERVIELLE_PUBLICACION_URL`: URLs del mismo ambiente del banco.
- `EURE_SUPERVIELLE_USERNAME`, `PASSWORD`, `CLIENT_ID`, `CLIENT_SECRET`, `IBM_CLIENT_ID`: credenciales (todos con prefijo `EURE_SUPERVIELLE_`).
- `EURE_SUPERVIELLE_CONVENIO`, `TIPO_PUBLICACION=Deuda`, `MODALIDAD=Cerrada`.
- El convenio debe estar escrito como entero positivo sin ceros iniciales, espacios ni signos, dentro del rango entero de PHP. Se rechazan valores como `0012345` antes de pedir token o publicar; no se normalizan silenciosamente. Así el valor numérico enviado coincide con el texto guardado y comparado al consultar APIBANK. Esta validación no modifica filas existentes.
- `EURE_SUPERVIELLE_FORWARDED_HOST`, `FORWARDED_FOR`: encabezados opcionales heredados de la configuración C#.
- `EURE_SUPERVIELLE_SCOPE=boton-pago.publicar`, `TIMEOUT_SECONDS=30`, `VENCIMIENTO_DIAS=1`.
- `EURE_SUPERVIELLE_CERT_PATH`, `KEY_PATH`, `KEY_PASSWORD`: certificado mTLS y clave privada, fuera del directorio público. Si se configura uno, deben estar disponibles ambos archivos. No se desactiva la validación TLS del servidor. El manual exige mTLS: la disponibilidad/instalación del certificado del convenio sigue pendiente de verificación real.
- `EURE_SUPERVIELLE_CHECKOUT_HOSTS`: hosts exactos separados por coma; por defecto `recaudaciones.supervielle.com.ar`. Para otro ambiente, usar solo el host confirmado por el banco, sin comodines.
- `EURE_SUPERVIELLE_CA_BUNDLE`: archivo opcional de autoridades certificadoras para validar el servidor, distinto del certificado mTLS del cliente. Si está vacío, usa la configuración de confianza de PHP. El diagnóstico ejecutado por el usuario devolvió cURL 60; PHP local no tenía `curl.cainfo` ni `openssl.cafile` configurados. Se configuró en el `.env` local el archivo CA existente de Git (`C:/Program Files/Git/mingw64/etc/ssl/certs/ca-bundle.crt`), manteniendo la verificación TLS en token y publicación. Esta ruta es propia del equipo; no copiarla a producción. Falta repetir el diagnóstico desde la terminal del usuario para confirmar la conexión real.

Cambiar institución no cambia base de datos, convenio ni ambiente bancario. No se modificaron esos destinos durante la implementación.

Preparación del 9 de noviembre: el `.env` local queda con los tres parámetros en `N` para publicar ISI sin pagos en línea. Configurar también esos valores en el entorno de destino; el `.env` local no se despliega con el código. Si el servidor utiliza configuración cacheada, regenerarla con `php artisan config:cache` dentro del procedimiento habitual de publicación. No se realizó ningún despliegue. El webhook sigue controlado por `EURE_SUPERVIELLE_WEBHOOK_ENABLED`, restringido a ISI, y no se habilita al mostrar el botón.

## Reenvíos y errores

Verificación de la selección por parámetros del 9 de noviembre: las ocho combinaciones de botones en ISI e IFES, bloqueo de métodos apagados, envío por el distribuidor común y aislamiento de intentos por institución. Suite PHP completa: 154 pruebas y 2225 comprobaciones aprobadas; 3 pruebas de formulario React aprobadas; Pint de los archivos revisados y sintaxis del controlador legacy aprobados. No hubo llamadas reales a proveedores ni cambios en contratos móviles.

Los intentos se almacenan en la caché del servidor hasta dos días después del vencimiento. Se comprueba el usuario propietario y su relación actual con el alumno en cada acceso. Importe y alumno de la publicación provienen del intento guardado, no de campos reenviados al confirmar.

Un bloqueo atómico protege tanto la preparación como la publicación. El mismo usuario/alumno/importe/vencimiento reutiliza el intento: una segunda confirmación abre el enlace ya obtenido. No representa una nueva cuota ni un segundo pago. La caché debe ser persistente y compartida entre trabajadores (en este proyecto, `file`; si hay varios servidores, usar una caché común con locks). No vaciarla durante operaciones pendientes. Esta protección temporal complementa el registro durable en `web_supervielle_publications`, incorporado el 30 de noviembre.

Ante un 401 de publicación se renueva el token y se reintenta una vez. Ante cualquier error, el botón de continuar permanece visible pero deshabilitado, y el servidor impide reenviar el mismo intento, incluso si el error ocurrió al obtener el token. Esto también se aplica a intentos guardados antes de esta regla. Timeout, HTTP 5xx o respuesta exitosa incompleta/insegura dejan el intento indeterminado: no se repite la publicación automáticamente ni desde el mismo intento. Un proceso interrumpido después del envío queda en proceso y tampoco se reenvía. No se imprime la respuesta cruda del banco ni excepciones con credenciales.

## Evidencia y límites

Para diagnosticar únicamente la autenticación, ejecutar `php scripts/diagnostico-supervielle.php` desde la raíz del proyecto. No publica deudas ni muestra el token o secretos. Los fallos nuevos de token registran la etapa, el estado HTTP, un código OAuth reconocido o el código numérico de cURL en el log de Laravel; no registran cuerpos de respuesta ni mensajes crudos de excepciones. El fallo original de la pantalla no conservó ese detalle. La comparación de configuración cargada con el C# confirmó coincidencia de credenciales, convenio, URLs y encabezados; eso no prueba que el banco los acepte actualmente. La solicitud de token desde la sesión del agente quedó bloqueada por su proxy local restringido (cURL 7), por lo que no determina la causa del fallo del portal.

Las pruebas aisladas del diagnóstico y el error de token aprobaron 9 casos y 93 comprobaciones.

Contrato: `docs/APIBANK Recaudaciones, Seguridad y Access Token-rendicion V.1.3.1 3.pdf`, páginas 4–12, y respuesta exitosa aportada por el usuario (`hash`, `link_de_pago`, `errores`). El C# sirve de referencia para token y publicación. No se ejecutó el C# ni se alteró su configuración.

Las pruebas del portal usan SQLite en memoria y HTTP simulado. Las del cliente HTTP usan un servidor local con credenciales ficticias; no comprueban la aceptación del convenio, certificados o credenciales reales. La CLI de Postman no arranca por una política local de Private Cloud; no se instaló ni modificó esa herramienta.

Verificación local del 4 de noviembre: suite PHP completa, **133 pruebas y 1966 comprobaciones**, aprobada; TypeScript y Pint de los archivos PHP revisados, aprobados. El build de Vite se intentó, pero el entorno bloqueó un proceso auxiliar con `spawn EPERM`; queda ejecutar `npm run build` en la terminal del usuario. No se validó visualmente el recorrido en navegador durante esta implementación.

Impacto móvil: se conservan los métodos API, tokens, vistas `appshow` y sus recursos. `POST /cc/pagar` es la ruta web del formulario Blade histórico y de React; ahora verifica los parámetros de cada medio y deriva Supervielle a su confirmación. Los métodos de descarga y notificaciones existentes no se modificaron. La ruta de webhook nueva se detalla más abajo. Esta revisión y los tests no equivalen a validación en dispositivo.

No se realizaron publicaciones reales, notificaciones, imputaciones, cambios de base compartida ni despliegues. La prueba real del convenio y el circuito de confirmación/imputación del cobro quedan fuera de esta etapa.

## Corrección del formulario de inicio

Revisión posterior: el campo oculto `metodo` se modificaba directamente pero conservaba `defaultValue=""`; React podía restaurar ese valor al mostrar el estado de carga. El formulario ahora controla el medio mediante estado React y confirma el valor antes de serializar el POST. Los botones permanecen habilitados durante ese envío nativo, con protección de reentrada por referencia y estado accesible; los errores de `metodo` también se muestran al regresar a la cuenta.

El formulario está separado en `FamilyOnlinePayment.tsx` para verificar su HTML con React sin iniciar sesiones reales ni acceder al banco. Las pruebas se ejecutan con `node tests/js/payment-form.test.mjs`. La revisión interactiva de Chrome no pudo realizarse porque Computer Use no recibió aprobación de acceso.

## Circuito de imputación por webhook (30 de noviembre de 2026)

Esta sección reemplaza la preparación anterior de dos tablas y la política de respuestas de error. El usuario confirmó que APIBANK no reintenta los avisos. El controlador responde siempre HTTP 200; eso no prueba cobro, consulta exitosa ni imputación.

### Una tabla por botón

`web_supervielle_publications` registra cada intento antes del POST al banco, incluso si el webhook está deshabilitado o en modo solo log. La confirmación previa sigue en caché; el registro durable se crea cuando se solicita efectivamente publicar. Sin tabla disponible no se llama al banco.

| Campos | Significado |
|---|---|
| `attempt_id` | UUID propio, clave primaria; se envía como identificador a APIBANK y como `@Cadena` al SP. Nunca se regenera al recibir un webhook. |
| `hash`, `payment_url`, `published_at` | Respuesta de publicación. Hash único y nullable hasta obtenerla. |
| `client`, `agreement`, `student_id` | Institución, convenio y alumno. |
| `amount`, `due_date` | Importe solicitado y vencimiento. |
| `status` | Exclusivamente `PENDIENTE` o `IMPUTADO`. |
| `payment_id`, `bank_status`, `payment_method`, `paid_amount`, `paid_at` | Datos verificados de APIBANK. Identidad de pago única por cliente/convenio. |
| `posted_at` | Fecha de imputación confirmada. |
| `last_checked_at`, `last_successful_check_at`, `next_check_at` | Seguimiento y preparación del futuro barrido. |
| `needs_review`, `last_error` | Revisión manual y error controlado, sin cuerpos bancarios ni excepciones SQL crudas. |
| `created_at`, `updated_at` | Auditoría de la fila. |

El borrador local está en `temp/migrations/2026_11_04_000001_create_supervielle_ledger.php`, excluido de Git, para trasladarlo a **docentes**. Reemplaza al borrador de dos tablas que no se había aplicado. Incluye índices únicos filtrados para permitir múltiples NULL en SQL Server y un índice por estado/próxima consulta. No hay migración desplegable en este repositorio. Si el esquema viejo llegó a instalarse por otro medio, hay que preparar una migración de adaptación en docentes; no borrar tablas con información.

Los estados pendientes también abarcan fallos de publicación: una fila sin hash aún no permite consultar `/estado`. Una respuesta perdida se conserva como `publication_uncertain`; no se repite automáticamente el POST. Si se obtuvo hash/enlace pero falla su persistencia, permanecen en la caché del intento, la pantalla bloquea la continuación y requiere conciliación. No confundir ausencia de hash con ausencia de deuda en el banco.

### Procesamiento

1. El webhook registra la llegada, con `receipt_id` independiente del UUID contable.
2. Solo procesa GET para ISI, con webhook habilitado y modo solo log apagado. Exige UUID válido para procesamiento; los smoke sin UUID siguen admitidos en modo solo log.
3. Busca el hash en la tabla, dentro del convenio activo. Un hash desconocido se registra como `unknown_publication`; no se inventa alumno ni se imputa.
4. Consulta `GET {publication_url}/{hash}/estado` con scope `boton-pago.consultar`. Verifica convenio, identificadores de alumno/UUID, importe de publicación y estructura de todos los pagos antes de imputar.
5. Guarda el pago seleccionado y la consulta exitosa. Los importes y fechas usados por el SP provienen de APIBANK, no de la petición entrante.
6. Ante aprobado (1) o acreditado (2), llama a `dbo.SP_WEB_CobroWeb`. Solo marca `IMPUTADO` cuando el SP termina correctamente.

Se permite **una imputación por botón**. Más de un pago aprobado distinto requiere revisión, sin elegir uno silenciosamente. Pendiente (3) permanece PENDIENTE; reversado (4), anulado (5), importe discrepante o cambios incompatibles en el pago quedan con `needs_review=true`. No hay reversos contables automáticos. Si ya estaba IMPUTADO, conserva ese estado y señala la revisión. La revisión es explícita: no se libera automáticamente al recibir otro aviso.

No se rechaza una publicación por estar vencida: el pago pudo hacerse antes y avisarse después. Las fechas bancarias sin zona se interpretan en Buenos Aires; las que traen offset se convierten a Buenos Aires. El SP recibe su fecha de pago con conversión SQL de estilo 121 a `smalldatetime` (con la precisión propia de ese tipo).

El medio de pago `id_medio_pago=0` (`ModoQrPct`) también es válido: fue observado en una respuesta real de APIBANK el 30 de noviembre de 2026, aunque no figuraba entre los valores 1, 2 y 3 del manual usado inicialmente. Su estado aprobado/acreditado y los demás datos se verifican igual. Una publicación que falló por este valor puede reprocesarse con el mismo hash después de actualizar el código; no hace falta generar otro botón ni volver a pagar. La regresión local cubre la recuperación del pendiente y la duplicación del aviso sin otro recibo, con banco y SP simulados.

### Volver desde el banco

Después de publicar, la pantalla del intento muestra «Ya generaste un enlace de pago», con **Ver mis pagos**, **Volver a cuenta corriente** y, si corresponde, **Retomar el pago**. Esta última opción reutiliza el enlace existente; no crea otra publicación. Se actualizan los datos al montar la pantalla y al restaurarla desde la caché de navegación del navegador, bloqueando la continuación mientras se consulta o si falla la actualización.

El estado se lee de nuestra tabla, sin consultar APIBANK desde esta pantalla: `IMPUTADO` se presenta como pago registrado (consultar su estado en Mis pagos); aprobado/acreditado todavía pendiente se presenta como registro en proceso; una revisión requiere contactar a la institución. Estos casos, la falta de acceso al registro y el vencimiento impiden retomar el pago. El POST también verifica el estado para cubrir formularios viejos. Si aún no hay confirmación, se advierte que puede demorar y que se revisen los pagos antes de intentarlo nuevamente. Volver del banco nunca se interpreta como pago exitoso.

Si el pago está `IMPUTADO` y sin revisión, al regresar se reemplaza la pantalla del enlace por **Recibimos tu pago**, con estudiante, importe efectivamente abonado (`paid_amount`) y fecha bancaria (`paid_at`, enviada con zona de Buenos Aires). Se oculta el vencimiento del enlace y no se ofrece retomar el pago. Se conservan **Ver mis pagos** y **Volver a cuenta corriente**. Un enlace vencido no muestra advertencia de vencimiento sobre un pago ya registrado. Los pendientes, errores o pagos en revisión no muestran esta confirmación.

Se conserva la autorización por usuario/alumno y los logins de prueba. No se envían emails/SMS. Este cambio no agrega barrido ni modifica la duración existente del intento en caché: cuando deja de estar disponible, la ruta conserva su respuesta 410.

### Stored procedure e idempotencia

Firma aportada por el usuario:

```sql
dbo.SP_WEB_CobroWeb
    @codAlumno int,
    @fecha smalldatetime,
    @Monto money,
    @Cadena varchar(4000)
```

El SP consulta `RecibosWeb` por alumno y `cadena LIKE '%' + @Cadena + '%'`; si ya existe recibo retorna normalmente, de lo contrario inserta. El adaptador envía cuatro parámetros enlazados, con el `attempt_id` de 36 caracteres en `@Cadena`, sin agregar el receipt_id del webhook. Una ejecución normal, incluido el duplicado, es éxito; errores SQL abortan la imputación.

El SELECT y el INSERT del SP no son por sí solos un control atómico. Nuestro procesador usa un lock de caché por hash para evitar consultas simultáneas y, como protección en SQL, una transacción corta con `lockForUpdate` de la publicación, relectura de estado, llamada al SP y marca IMPUTADO en la misma conexión. Laravel traduce el bloqueo SQL Server a `rowlock, updlock, holdlock`. No mantiene la transacción durante la llamada HTTP ni reintenta automáticamente la transacción. El SP suministrado no confirma la transacción exterior.

Si falla el SP o la marca IMPUTADO, la transacción revierte ambos, pero los datos bancarios guardados previamente permanecen en la fila PENDIENTE. Se conserva la etapa del error y una fecha de próxima consulta. Si ya había un recibo con ese UUID y la fila seguía pendiente, el SP retorna sin insertar otro y se completa la marca. No se cambia el SP, RecibosWeb ni sus índices.

### Respuesta y registro

Todas las respuestas generadas por el controlador son **HTTP 200**, incluso ante hash desconocido, deshabilitación, método incorrecto, fallo de APIBANK, base, SP o log. No se interpretan como confirmación de imputación.

El modo solo log conserva `status=success` y `receipt_id`. En procesamiento el JSON informa `status=received`, `receipt_id` y un resultado: `posted`, `already_posted`, `pending`, `needs_review`, `unknown_publication`, `busy`, `ignored` o `processing_failed`. Los resultados también quedan en el log, correlacionados por receipt_id. Si el archivo dedicado falla se intenta un aviso en el log general; no se impide el procesamiento por un fallo del logger.

Archivo diario: `storage/logs/supervielle-webhook-AAAA-MM-DD.log`, retención 60 días, separador de 80 guiones. Guarda método, IP, hash limitado, fecha, modo, `http_status=200`, resultado y, cuando corresponde, `validation_status` con la causa de descarte. Conserva el filtrado de datos sensibles de query/cuerpo y la lista limitada de headers. Authorization, cookies, archivos y cuerpos crudos no se registran. Los campos `payment_verified=false` y `payment_posted=false` de la entrada inicial describen la llegada antes de procesar; el resultado posterior y la tabla indican qué ocurrió.

**Límite del 200:** las solicitudes detenidas antes del controlador por Nginx/Apache, PHP, CORS, mantenimiento, tamaño máximo o middleware/límite API pueden tener otra respuesta. Se mantienen esas protecciones y se investigan en los logs correspondientes. No se exige sesión familiar; no aplican los logins permitidos del botón al webhook.

### Barrido e históricos

**No se implementó scheduler, job de barrido ni reintento automático.** `next_check_at` e índice quedan preparados. Un pendiente consultable se programa tentativamente a cinco minutos; filas sin hash, con revisión manual o ya imputadas no se consideran listas para un barrido automático. La periodicidad definitiva y el proceso quedan para otra etapa.

Como el banco no reintenta, devolver 200 ante una falla no garantiza su recuperación. Por ahora deben revisarse pendientes/errores y reprocesar controladamente el mismo hash una vez corregida la causa. Repetirlo con procesamiento habilitado puede imputar un cobro real; debe hacerse solo para una publicación verificada. Si SQL/logs estaban totalmente caídos, también hay que reconciliar contra el banco.

Las publicaciones creadas antes de este cambio, en modo solo log, no quedaron en esta tabla y no se importan automáticamente desde la caché. Activar el modo completo no recupera sus datos ni los avisos pasados. Requieren conciliación e incorporación validada antes de procesarlas; no volver a publicar la deuda para solucionar esa ausencia.

### Activación por el usuario

1. Trasladar y aplicar la migración de una tabla desde **docentes**, en la base correspondiente. Verificar la existencia/permisos de `dbo.SP_WEB_CobroWeb` y su implementación aportada. No ejecutar migraciones desde este repositorio.
2. Publicar juntos los cambios de `FamilySupervielleController`, `SuperviellePublicationStore`, `SupervielleWebhookController`, `SupervielleWebhookProcessor`, `SuperviellePaymentPoster` y sus dependencias existentes.
3. Para recepción y prueba del registro se puede mantener `WEBHOOK_LOG_ONLY=true`. Con el código nuevo, generar botones ya requiere la tabla en cualquier modo.
4. Cuando corresponda habilitar imputación, configurar:

```dotenv
EURE_SUPERVIELLE=S
EURE_SUPERVIELLE_TEST_MODE=true
EURE_SUPERVIELLE_TEST_LOGINS=29648818
EURE_SUPERVIELLE_WEBHOOK_ENABLED=true
EURE_SUPERVIELLE_WEBHOOK_LOG_ONLY=false
EURE_SUPERVIELLE_CONSULT_SCOPE=boton-pago.consultar
```

Conservar URLs/credenciales reales del convenio y CA propia del servidor. Ejecutar `php artisan config:cache` dentro del despliegue habitual. No vaciar la caché de intentos pendientes. No hace falta build de frontend para este cambio.

URL registrada (GET):

```text
https://colegioisi.educatio.ar/api/tercerizados-cobranza/supervielle/notificacion-pago/{{hash}}
```

Para comprobar el circuito real, generar un botón nuevo permitido, verificar su fila PENDIENTE/hash/enlace y, después del pago, correlacionar el webhook, consulta y fila IMPUTADO con RecibosWeb. La duplicación del aviso no debe generar otro recibo. Un smoke `/una` verifica recepción/log únicamente; en modo completo se ignora para imputación.

El agente no aplicó migraciones, no modificó el SP ni bases compartidas, no realizó cobros ni desplegó. El `.env` local y el bloque de producción temporal conservan el modo solo log; la activación queda a cargo del usuario.

### Validación

Verificación del 30 de noviembre: **178 pruebas PHP y 2554 comprobaciones aprobadas**, Pint aprobado y sintaxis del borrador de migración verificada. Las pruebas fuerzan la disponibilidad del botón independientemente del `.env` local. Se cubre también la representación en mayúsculas de UUID que puede devolver SQL Server.

Las pruebas locales usan SQLite en memoria, un SP simulado con la lógica suministrada y respuestas de APIBANK basadas en el manual. Verifican persistencia aun con webhook apagado/solo log, pago aprobado/acreditado, duplicados, recuperación con mismo UUID, rollback de recibo/marca, pendiente, reversos, importes discrepantes, múltiples pagos, error bancario, hash desconocido, bloqueo y respuesta 200 incluso si falla el log. El adaptador SQL se comprueba con los parámetros exactos; no se ejecuta el SP real.

Esto no valida concurrencia real, permisos, triggers ni comportamiento del driver en SQL Server. Tampoco constituye una prueba real del banco o de la app móvil. No se modificaron contratos, rutas ni vistas móviles ni medios de pago de otros proveedores.
