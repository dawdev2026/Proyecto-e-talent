# Promociones y validación local de QA

## Responsabilidades y orden

GitHub gestiona ramas, Pull Requests y CI. Mantener el recorrido
`feature/* → development → qa → produccion`. Antes de iniciar o reanudar
cualquier consulta remota, revisar Desarrollo en Docker y presentar los cambios,
archivos, commits, exclusiones, validaciones y acciones al usuario. Esperar
su aprobación explícita. La deploy key de Git nunca sustituye la autenticación
del servidor. Cada operación externa conserva su autorización propia.

Los workflows de PR son de lectura. Comprueban referencias y rutas. Las
referencias no acreditan por sí mismas la veracidad de una revisión.
No publicar los registros locales. No usar runners para acceder a QA,
probar páginas ni gestionar credenciales de pruebas. El seguimiento automático
está retirado. Verificar por separado que no queden tareas programadas antiguas.

## Configuración requerida antes de permitir promociones

La administración del repositorio debe verificar, con autorización independiente,
las protecciones de las tres ramas y los entornos de aprobación. Impedir pushes
directos, excepciones de administrador, fusión automática, squash y rebase en el
flujo protegido. Exigir revisión independiente, invalidar revisiones obsoletas y
exigir controles vigentes para la base y el origen. Proteger modificaciones a
workflows. Si la plataforma no permite aplicar los controles, detener la promoción.

| Destino | Origen admitido | Controles y aprobación |
|---|---|---|
| development | feature/* | Verify PR route y Validate e-talent, revisión de evidencia de Desarrollo |
| qa | development | Ambos controles y Review development to QA con revisores de aprobacion-qa |
| produccion | qa | Ambos controles y Review QA to production con revisores de aprobacion-produccion y QA local completo |

Antes de la primera publicación, neutralizar bajo autorización cualquier
automatización anterior que pudiera fusionar por un push o una ejecución de QA.
Confirmar qué versión de los controles está efectiva en la rama de destino.
La activación y la verificación real de estas reglas pertenecen a una fase independiente.

## Una revisión por PR y versión

1. Obtener autorización para las consultas y el PR. Actualizar las referencias
   locales autorizadas. Revisar el origen limpio, su SHA completo y el de la base.
   Preparar en un directorio privado externo una entrega local estricta del origen
   en Desarrollo. Incluir los archivos cambiados que existen y registrar aparte
   las eliminaciones de la comparación. Conservar cada registro por versión.
2. En el cuerpo del PR incluir una línea exacta
   `Revision-local: SHA_ORIGEN SHA_BASE SHA256_JSON`. Para Producción añadir
   `QA-local: SHA_ORIGEN SHA256_QA`. Usar hashes hexadecimales en minúsculas.
   Solo publicar estas referencias. El revisor contrasta los informes externos
   con su contenido, versiones y aprobaciones. Una referencia parcial no basta.
3. Exigir todos los controles completos, incluidas las validaciones que imponga
   el repositorio. Verificar en el PR vigente que la revisión corresponde al
   mismo repositorio, origen, base y versión. Con aprobación explícita de fusión,
   ejecutar el control local previo descrito en el procedimiento privado.
   Si cambia el SHA o se modifica el alcance o la evidencia, reiniciar la revisión.
4. Solo una persona autorizada puede solicitar la fusión. Usar la estrategia de
   merge que conserva el origen y exigir `--match-head-commit SHA_ORIGEN` al
   fusionar el PR. Sin opciones de administración ni colas automáticas. Si la
   base cambió, detenerse. El contenido resultante debe coincidir con el
   revisado. Integrar divergencias primero en Desarrollo y volver a probar.
5. Actualizar la referencia autorizada del destino y comprobar el resultado.
   Debe tener como padres la base anterior y el SHA aprobado, en ese orden,
   y el mismo árbol que el origen revisado. Registrar PR, ambos SHA, árbol y
   resultado. Una divergencia bloquea el despliegue y exige revisión.

## QA desplegado desde el equipo autorizado

Exigir autorización del despliegue y de sus consultas Git, VPN activa, destino
comprobado y reversión aprobada. Usar exclusivamente `scripts/qa-deploy-rsync.sh`.
Indicar SHA de fusión de QA, modo explícito (1 para simulación, 0 para aplicar)
y directorio privado del PR. Ambos modos consultan servicios externos. No son
pruebas aisladas. Verificar la simulación y emplear la misma versión y destino.
Mantener la identidad de SSH verificada y la configuración propia de QA.

La transferencia excluye archivos protegidos, incluidas todas las variantes
de `.htaccess` y `.ini`, secretos, datos, cargas, almacenamiento y herramientas
locales. El `.htaccess` raíz de Producción nunca se copia a QA. No se ejecutan
cambios SQL, migraciones ni seeds. El endpoint /login debe devolver HTTP 200.
Si falla la copia, la verificación o el endpoint, detener el flujo. No repetir
una operación de resultado incierto. Revisar restauración y corregir en Desarrollo.

## Pruebas locales tras el despliegue

Usar el navegador de Codex contra el QA ya desplegado. Comprobar el recibo del
despliegue y que no haya una versión posterior. Registrar la cobertura y las
observaciones sin usuarios, contraseñas, datos personales ni direcciones privadas.

- Comprobar acceso público, inicio de sesión autorizado y pantallas autenticadas.
  Revisar persistencia de sesión, permisos por rol y aislamiento.
- Recorrer las rutas internas aplicables. Verificar contenido, estados HTTP y
  redirecciones. No activar enlaces destructivos durante la exploración.
  Probar formularios y operaciones de escritura solo con datos y permiso adecuados.
- Revisar teclado, orden de foco, etiquetas y lector de pantalla, contraste,
  mensajes de error y comportamiento adaptable. Registrar incidencias por vista.
  Bloquear la promoción ante hallazgos sin resolver o gravedad desconocida.
- Si hay descargas o exportaciones incluidas, revisar permisos, estado HTTP,
  disposición y contenido no vacío. Justificar explícitamente si no aplican.
- Repetir pruebas fallidas y regresiones tras cada corrección promovida. Registrar
  la nueva versión desplegada y volver a validar. Una revisión pública o parcial
  no permite promover.

El comprobador `qa-platform.spec.mjs` lee exclusivamente archivos locales.
Comprueba que el registro funcional y de accesibilidad corresponde al recibo
de despliegue. La validación del registro complementa la revisión humana.

## Datos y Producción

Las operaciones de datos requieren alcance independiente, confirmación de la
configuración autorizada del ambiente, revisión DBA, respaldo, reversión y
validación posterior. No deducir destinos de ejemplos históricos. Producción
se rige exclusivamente por su procedimiento local aprobado. La fusión a la
rama produccion por sí misma nunca inicia la transferencia al servidor.
