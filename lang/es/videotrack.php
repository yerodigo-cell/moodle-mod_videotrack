<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * VideoTrack (mod_videotrack)
 *
 * @package     mod_videotrack
 * @copyright   2026 EduPlugins Studio
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['accentcolor'] = 'Color de acento';
$string['accentcolor_help'] = 'Selecciona un color para personalizar la barra de progreso y los acentos del reproductor (el color azul predeterminado es #0ea5e9).';
$string['backtocourse'] = 'Volver al curso';
$string['captionsfile'] = 'Subtítulos (archivo VTT o SRT)';
$string['captionsfile_help'] = 'Sube un archivo WebVTT (.vtt) o SubRip (.srt) para mostrar subtítulos cerrados en el reproductor de video.';
$string['close'] = 'Cerrar';
$string['completed'] = 'Completado';
$string['completiondetail:targetpercent'] = 'Ver al menos el {$a}% del video';
$string['completionwatch'] = 'El estudiante debe ver al menos';
$string['ctrl_fullscreen'] = 'Pantalla completa';
$string['ctrl_mute'] = 'Silenciar / Activar sonido';
$string['ctrl_playpause'] = 'Reproducir / Pausar';
$string['ctrl_subtitles'] = 'Subtítulos / CC';
$string['defaultuserinitial'] = 'U';
$string['displayandplayback'] = 'Visualización y reproducción';
$string['displaymode'] = 'Visualización en la página del curso';
$string['displaymode_help'] = 'Elige cómo se presenta la actividad en la página del curso: como página de actividad estándar, como tarjeta resumen que abre el reproductor en una ventana emergente (popup), o con el reproductor incrustado directamente en la página del curso.';
$string['displaymode_inline'] = 'Reproductor incrustado directamente en la página del curso';
$string['displaymode_page'] = 'Página de actividad estándar';
$string['displaymode_popup'] = 'Tarjeta en la página del curso (abre el reproductor en popup)';
$string['duration_detected'] = 'Duración detectada automáticamente: {$a}';
$string['duration_detecting'] = 'Detectando duración del video...';
$string['duration_manual_hint'] = 'La detección automática no está disponible para esta fuente. Ingresa la duración total (HH:MM:SS).';
$string['error_durationrequired'] = 'Por favor, ingresa una duración total del video mayor a 00:00:00 cuando el porcentaje mínimo de visualización está habilitado.';
$string['error_gdrivemanualrequired'] = 'Para videos de Google Drive con porcentaje de visualización requerido, debes habilitar el seguimiento de tiempo manual e indicar la duración del video, o desactivar la condición de porcentaje mínimo.';
$string['error_gdrivemanualtime'] = 'Por favor, ingresa una duración total del video mayor a 00:00:00 cuando el seguimiento de tiempo manual está habilitado.';
$string['error_invalidcolor'] = 'Por favor, ingresa un código de color hexadecimal válido (ej. #0f6cbf).';
$string['error_invalidpercent'] = 'Por favor, ingresa un porcentaje válido entre 1 y 100.';
$string['error_nouploadorurl'] = 'Debes proveer una URL externa O subir un archivo de video local.';
$string['eventcoursemoduleviewed'] = 'VideoTrack visualizado';
$string['externalmedia_loadbtn'] = 'Cargar video externo';
$string['externalmedia_notice'] = 'Esta actividad carga el video directamente desde {$a}. Al continuar, tu navegador se conectará con ese proveedor externo, el cual recibirá tu dirección IP y los encabezados estándar de conexión.';
$string['externalmedia_remember'] = 'No volver a mostrar para {$a}';
$string['externalmedia_title'] = 'Contenido de video externo';
$string['externalnotice'] = 'Aviso de privacidad para medios externos';
$string['externalnotice_desc'] = 'Mostrar un aviso antes de conectar el navegador del estudiante con un proveedor de video externo (YouTube, Google Drive o URL externa)';
$string['externalnotice_help'] = 'Cuando está activo (recomendado para proveedores externos), el estudiante ve un aviso breve indicando el servidor externo antes de cargar el video, con la opción de no volver a mostrarlo para ese proveedor. Desmárcalo únicamente si el servidor pertenece a tu propia institución o ya está cubierto por la política de privacidad de tu plataforma.';
$string['focusmode'] = 'Modo Enfoque (Focus Mode)';
$string['focusmode_badge'] = 'Modo Enfoque';
$string['focusmode_desc'] = 'Pausar automáticamente el video al cambiar de pestaña o de ventana (en videos de Google Drive se pausará la barra de progreso, no el reproductor)';
$string['focusmode_help'] = 'Cuando está activo, el video se pausará automáticamente si el estudiante cambia a otra pestaña del navegador o ventana de aplicación, mostrando un indicador de Modo Enfoque en la esquina superior derecha de la tarjeta. Nota: Por restricciones del reproductor de Google Drive, en videos de Google Drive este modo pausa el avance de la barra de progreso y no el video en sí.';
$string['focusmode_paused'] = 'Pausado — Mantén esta ventana activa';
$string['gdrivedisclaimer'] = 'Para una mejor experiencia y un seguimiento exacto, te recomendamos subir el video a YouTube o adjuntar el archivo MP4 directamente a Moodle. El seguimiento manual para Google Drive se ofrece solo como una alternativa de respaldo.';
$string['gdrivenotrack'] = 'Este video está incrustado desde Google Drive. El rastreo de progreso no está disponible para este reproductor.';
$string['highestpercent'] = 'Mayor porcentaje visto';
$string['isgdrive'] = 'Habilitar seguimiento de tiempo manual (Google Drive)';
$string['isgdrive_help'] = 'Marca esta casilla si el video es de Google Drive o un reproductor que no soporta rastreo automático. El progreso se medirá según el tiempo que el estudiante mantenga activa la página.';
$string['lastaccess'] = 'Último acceso';
$string['manualresumehint'] = 'Los videos de Google Drive requieren adelanto manual. Por favor, reproduce el video y avanza hasta la marca de tiempo guardada.';
$string['manualresumetitle'] = 'Progreso guardado';
$string['manualtime'] = 'Duración total del video (HH:MM:SS)';
$string['manualtime_help'] = 'Duración total del video en horas, minutos y segundos. Para YouTube, HeyGen, enlaces directos de video y archivos MP4/WebM subidos, se detecta automáticamente cuando es posible; también puedes ingresarla o ajustarla manualmente. Es obligatoria cuando hay un porcentaje mínimo de visualización requerido.';
$string['manualtime_hours_label'] = 'Horas';
$string['manualtime_hours_placeholder'] = 'hh';
$string['manualtime_minutes_label'] = 'Minutos';
$string['manualtime_minutes_placeholder'] = 'mm';
$string['manualtime_seconds_label'] = 'Segundos';
$string['manualtime_seconds_placeholder'] = 'ss';
$string['modulename'] = 'VideoTrack';
$string['modulename_help'] = 'La actividad VideoTrack permite incrustar un video y requerir que el estudiante visualice un porcentaje específico.';
$string['modulenameplural'] = 'VideoTracks';
$string['nohtml5video'] = 'Tu navegador no soporta video HTML5.';
$string['noresponses'] = 'Aún no hay registro de progreso para este video.';
$string['pluginadministration'] = 'Administración de VideoTrack';
$string['pluginname'] = 'VideoTrack';
$string['privacy:metadata:external_video_provider'] = 'Cuando el docente configura una URL de video externa (como YouTube, Google Drive o un servidor externo), el navegador del estudiante se conecta directamente a ese proveedor externo tras confirmar el aviso previo.';
$string['privacy:metadata:external_video_provider:ipaddress'] = 'La dirección IP del estudiante transmitida por su navegador al solicitar el reproductor o flujo de video externo.';
$string['privacy:metadata:external_video_provider:useragent'] = 'Los encabezados estándar de conexión del navegador (como User-Agent y Referer) enviados al cargar el medio externo.';
$string['privacy:metadata:external_video_provider:videourl'] = 'La URL externa configurada en la actividad que solicita el navegador del estudiante.';
$string['privacy:metadata:preference:external_consent'] = 'Almacena la lista de servidores de video externos para los cuales el usuario eligió no volver a mostrar el aviso previo.';
$string['privacy:metadata:videotrack_progress'] = 'Almacena el progreso de visualización de video del usuario y el estado de finalización.';
$string['privacy:metadata:videotrack_progress:highestpercent'] = 'El mayor porcentaje del video que el usuario ha visto.';
$string['privacy:metadata:videotrack_progress:highesttime'] = 'El tiempo máximo de reproducción en segundos alcanzado por el usuario.';
$string['privacy:metadata:videotrack_progress:iscompleted'] = 'Indica si el usuario ha completado el porcentaje objetivo requerido.';
$string['privacy:metadata:videotrack_progress:timecreated'] = 'El momento en que se creó el registro de progreso.';
$string['privacy:metadata:videotrack_progress:timemodified'] = 'El momento en que se modificó por última vez el registro de progreso.';
$string['privacy:metadata:videotrack_progress:userid'] = 'El ID del usuario.';
$string['privacy:metadata:videotrack_reactions'] = 'Información sobre las reacciones del usuario durante la reproducción del video.';
$string['privacy:metadata:videotrack_reactions:reaction'] = 'El tipo de reacción enviada por el usuario.';
$string['privacy:metadata:videotrack_reactions:timecreated'] = 'La fecha y hora en que se registró la reacción.';
$string['privacy:metadata:videotrack_reactions:timeoffset'] = 'El segundo del video en el que ocurrió la reacción.';
$string['privacy:metadata:videotrack_reactions:userid'] = 'El ID del usuario que envió la reacción.';
$string['privacy:metadata:videotrack_sessions'] = 'Almacena el estado efímero de las sesiones de reproducción verificadas por el servidor y las marcas de tiempo de tokens por tramo.';
$string['privacy:metadata:videotrack_sessions:anchorposition'] = 'La posición inicial de reproducción verificada en segundos al iniciar la sesión del reproductor.';
$string['privacy:metadata:videotrack_sessions:grantexpires'] = 'La fecha y hora de expiración del token efímero activo del tramo de reproducción.';
$string['privacy:metadata:videotrack_sessions:grantposition'] = 'La posición máxima en segundos habilitada por el token activo del tramo.';
$string['privacy:metadata:videotrack_sessions:streamedat'] = 'La fecha y hora en que se verificó la entrega del flujo de video local en la sesión.';
$string['privacy:metadata:videotrack_sessions:timecreated'] = 'La fecha y hora en que se creó la sesión de reproducción.';
$string['privacy:metadata:videotrack_sessions:timemodified'] = 'La fecha y hora en que se actualizó por última vez la sesión de reproducción.';
$string['privacy:metadata:videotrack_sessions:userid'] = 'El ID del usuario asociado a la sesión del reproductor.';
$string['privacy:metadata:videotrack_sessions:verifiedposition'] = 'La mayor posición de reproducción en segundos verificada por el servidor durante la sesión.';
$string['privacy:reactions'] = 'Reacciones en el video';
$string['privacy:sessions'] = 'Sesiones de verificación de reproducción';
$string['progressfree'] = 'Este video es de exploración libre. Puedes visualizarlo y adelantarlo a tu propio ritmo.';
$string['progresshint'] = 'Debes visualizar al menos el <strong>{$a}%</strong> del video para completar esta actividad.';
$string['progresstitle'] = 'Progreso de visualización';
$string['report'] = 'Reporte de progreso';
$string['resumebutton'] = 'Reanudar desde {$a}';
$string['student'] = 'Estudiante';
$string['subtitles'] = 'Subtítulos';
$string['successmsg'] = '¡Felicidades! Has alcanzado el porcentaje requerido. Ya puedes continuar.';
$string['targetpercent'] = 'Porcentaje requerido (%)';
$string['targetpercent_help'] = 'El porcentaje del video que el estudiante debe ver para completar la actividad (por defecto 80%). Desmarca esta condición si quieres que el video sea libre y se pueda adelantar sin restricciones.';
$string['transcription'] = 'Transcripción';
$string['transcriptionfile'] = 'Transcripción (archivo TXT)';
$string['transcriptionfile_help'] = 'Sube un archivo de texto plano (.txt) con la transcripción completa del video. Se mostrará debajo del reproductor dentro de una sección desplegable y accesible.';
$string['videoerror'] = 'Código de error de video: {$a}';
$string['videofile'] = 'Archivo de Video (Local)';
$string['videofile_help'] = 'Sube tu archivo de video MP4 aquí. Nota: Si ingresas una URL externa arriba, tendrá prioridad sobre este archivo.';
$string['videotrack:addinstance'] = 'Añadir un nuevo VideoTrack';
$string['videotrack:view'] = 'Ver VideoTrack';
$string['videotrack:viewreport'] = 'Ver reporte de progreso';
$string['videourl'] = 'URL del video (Externo)';
$string['videourl_help'] = 'Pega aquí el enlace de YouTube, HeyGen o URL directa MP4. Si prefieres subir un archivo directamente a Moodle, deja esto en blanco y usa el subidor de archivos de abajo.';
$string['watchvideo'] = 'Ver video';
