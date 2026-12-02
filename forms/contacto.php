<?php
/**
 * forms/contacto.php
 * Manejador seguro del formulario de contacto de KRNIVORO.
 *
 * Responde en texto plano para que funcione con el script "php-email-form"
 * del template: "OK" cuando el envío fue exitoso, o un mensaje de error.
 *
 * Endpoints:
 *   GET  /forms/contacto.php?action=token  -> {"token": "..."}  (token firmado anti-bot)
 *   POST /forms/contacto.php               -> envía el correo
 *
 * Lo usan todos los formularios del sitio. Cada uno envía un campo oculto
 * "form_source" (ver contactForms()) que define qué campos acepta, cuáles son
 * obligatorios y qué opciones son válidas en sus listas desplegables.
 * El envío por AJAX lo hace assets/js/contact-form.js.
 *
 * Medidas de seguridad / anti-spam:
 *   - Solo POST (y GET para el token), cabeceras de seguridad, sin caché.
 *   - Verificación de Origin/Referer contra dominios permitidos.
 *   - Token HMAC con marca de tiempo: impide envíos directos sin cargar la
 *     página y envíos "demasiado rápidos" (bots) o demasiado viejos.
 *   - Campo trampa (honeypot) invisible.
 *   - Límite de envíos por IP (rate limiting con archivo y flock).
 *   - Validación estricta de longitud, UTF-8, email y campos permitidos.
 *   - Protección contra inyección de cabeceras (CR/LF) en nombre y asunto.
 *   - Escapado HTML de todo el contenido del correo.
 *   - Puntuación de spam (enlaces, palabras clave, BBCode, etc.).
 *   - Los bots detectados reciben "OK" falso para no darles pistas.
 *   - Credenciales SMTP fuera del código (archivo de config no versionado
 *     o variables de entorno) y errores solo en el log del servidor.
 */

declare(strict_types=1);

// ---------------------------------------------------------------------------
// Cabeceras de seguridad
// ---------------------------------------------------------------------------
header('Content-Type: text/plain; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store, no-cache, must-revalidate');
ini_set('display_errors', '0');
date_default_timezone_set('America/Tijuana');

// ---------------------------------------------------------------------------
// Configuración
// ---------------------------------------------------------------------------
$config = loadConfig();

// ---------------------------------------------------------------------------
// Ruteo
// ---------------------------------------------------------------------------
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET' && ($_GET['action'] ?? '') === 'token') {
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['token' => createToken($config['secret'])]);
    exit;
}

if ($method !== 'POST') {
    header('Allow: POST');
    respond(405, 'Método no permitido.');
}

// ---------------------------------------------------------------------------
// 1. Origen de la petición
// ---------------------------------------------------------------------------
if (!isAllowedOrigin($config['allowed_hosts'])) {
    logEvent('origen no permitido', ['origin' => $_SERVER['HTTP_ORIGIN'] ?? '', 'referer' => $_SERVER['HTTP_REFERER'] ?? '']);
    respond(403, 'Solicitud no permitida.');
}

// Tamaño máximo del cuerpo (evita payloads enormes)
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 20000) {
    respond(413, 'El mensaje es demasiado grande.');
}

// ---------------------------------------------------------------------------
// 2. Rate limiting por IP
// ---------------------------------------------------------------------------
$ip = clientIp();
if (!rateLimitAllow($ip, $config['rate_limit_max'], $config['rate_limit_window'])) {
    logEvent('rate limit excedido', ['ip' => $ip]);
    respond(429, 'Has enviado demasiados mensajes. Intenta de nuevo más tarde.');
}

// ---------------------------------------------------------------------------
// 3. Honeypot y token de tiempo
// ---------------------------------------------------------------------------
if (trim((string)($_POST['website'] ?? '')) !== '') {
    logEvent('honeypot activado', ['ip' => $ip]);
    fakeSuccess();
}

$tokenCheck = verifyToken((string)($_POST['form_token'] ?? ''), $config['secret'], $config['min_seconds'], $config['max_seconds']);
if ($tokenCheck !== true) {
    logEvent('token inválido: ' . $tokenCheck, ['ip' => $ip]);
    if ($tokenCheck === 'demasiado rápido') {
        fakeSuccess();
    }
    respond(400, 'La sesión del formulario expiró. Recarga la página e inténtalo de nuevo.');
}

// ---------------------------------------------------------------------------
// 4. Validación y saneamiento
// ---------------------------------------------------------------------------
$forms = contactForms();
$source = (string)($_POST['form_source'] ?? 'contacto');
if (!isset($forms[$source])) {
    logEvent('form_source desconocido', ['ip' => $ip, 'source' => mb_substr($source, 0, 50)]);
    respond(400, 'Formulario no válido.');
}
$form = $forms[$source];
$specs = fieldSpecs();

$data = [];
$errors = [];

// Solo se procesan los campos que pertenecen a este formulario; cualquier otro se ignora.
foreach ($form['fields'] as $key) {
    [$min, $max, $singleLine] = $specs[$key];
    $required = in_array($key, $form['required'], true);

    $value = $_POST[$key] ?? '';
    if (!is_string($value)) {
        respond(400, 'Datos inválidos.');
    }
    if (!mb_check_encoding($value, 'UTF-8')) {
        respond(400, 'Datos inválidos.');
    }
    $value = cleanText($value, $singleLine);

    $len = mb_strlen($value, 'UTF-8');
    if ($required && $len === 0) {
        $errors[] = 'El campo "' . fieldLabel($key) . '" es obligatorio.';
    } elseif ($len > 0 && ($len < $min || $len > $max)) {
        $errors[] = 'El campo "' . fieldLabel($key) . "\" debe tener entre $min y $max caracteres.";
    } elseif ($len > 0 && isset($form['options'][$key]) && !in_array($value, $form['options'][$key], true)) {
        // Listas desplegables: solo se aceptan los valores ofrecidos en el formulario.
        $errors[] = 'Selecciona una opción válida en "' . fieldLabel($key) . '".';
    }
    $data[$key] = $value;
}

if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
    $errors[] = 'El correo electrónico no es válido.';
}
if (($data['phone'] ?? '') !== '' && !preg_match('/^\+?[0-9\s().-]{7,30}$/', $data['phone'])) {
    $errors[] = 'El teléfono no es válido.';
}
if (($data['date'] ?? '') !== '') {
    $dt = DateTime::createFromFormat('!Y-m-d', $data['date']);
    if (!$dt || $dt->format('Y-m-d') !== $data['date']) {
        $errors[] = 'La fecha no es válida.';
    } elseif ($dt < new DateTime('today') || $dt > new DateTime('+3 years')) {
        $errors[] = 'La fecha debe ser a partir de hoy.';
    }
}
if (($data['guests'] ?? '') !== '' && (!ctype_digit($data['guests']) || (int)$data['guests'] < 1 || (int)$data['guests'] > 500)) {
    $errors[] = 'El número de invitados no es válido.';
}

if ($errors) {
    respond(422, implode(' ', $errors));
}

// ---------------------------------------------------------------------------
// 5. Filtros de spam por contenido
// ---------------------------------------------------------------------------
$spamScore = spamScore($data + array_fill_keys(['name', 'company', 'subject', 'message'], ''), $config['spam_keywords'], $config['blocked_email_domains']);
if ($spamScore >= $config['spam_threshold']) {
    logEvent('spam detectado (score ' . $spamScore . ')', ['ip' => $ip, 'email' => $data['email']]);
    fakeSuccess();
}

// ---------------------------------------------------------------------------
// 6. Envío del correo
// ---------------------------------------------------------------------------
if (!sendMail($config, $form, $data, $ip)) {
    respond(500, 'No fue posible enviar tu mensaje en este momento. Intenta más tarde o escríbenos directamente a ' . $config['to_email'] . '.');
}

markTokenUsed();
rateLimitHit($ip);
respond(200, 'OK');


// ===========================================================================
// Funciones
// ===========================================================================

/**
 * Carga la configuración. Orden de búsqueda del archivo de credenciales:
 *   1. Ruta en la variable de entorno KRNIVORO_MAIL_CONFIG
 *   2. Un nivel arriba de la raíz pública (recomendado, fuera del webroot)
 *   3. forms/mail-config.php (ignorado por git)
 * Las variables de entorno SMTP_* tienen prioridad sobre el archivo.
 */
function loadConfig(): array
{
    $defaults = [
        'to_email'          => 'contacto@krnivoro.com',   // Destinatario configurable
        'to_name'           => 'Contacto KRNIVORO',
        'from_email'        => 'contacto@krnivoro.com',   // Debe pertenecer al dominio del SMTP
        'from_name'         => 'Sitio Web KRNIVORO',
        'subject_prefix'    => '[Contacto Web] ',

        'smtp_host'         => 'mail.krnivoro.com',
        'smtp_port'         => 465,
        'smtp_secure'       => 'ssl',                     // 'ssl' (465) o 'tls' (587)
        'smtp_user'         => '',
        'smtp_pass'         => '',

        'secret'            => '',                        // Clave para firmar tokens (32+ caracteres aleatorios)
        'allowed_hosts'     => ['krnivoro.com', 'www.krnivoro.com', 'localhost', '127.0.0.1'],

        'min_seconds'       => 4,                         // Tiempo mínimo para llenar el formulario
        'max_seconds'       => 7200,                      // Vigencia del token (2 h)
        'rate_limit_max'    => 5,                         // Envíos permitidos por IP...
        'rate_limit_window' => 3600,                      // ...en esta ventana (segundos)

        'spam_threshold'    => 5,
        'spam_keywords'     => [
            'viagra', 'cialis', 'casino', 'porn', 'xxx', 'crypto', 'bitcoin', 'forex',
            'loan', 'seo services', 'backlinks', 'rank your website', 'first page of google',
            'web traffic', 'escort', 'lottery', 'investment opportunity', 'binary options',
            'click here', 'unsubscribe', 'buy now', 'earn money', 'make money fast',
        ],
        'blocked_email_domains' => [
            'mailinator.com', 'guerrillamail.com', 'yopmail.com', '10minutemail.com',
            'tempmail.com', 'trashmail.com', 'sharklasers.com', 'dispostable.com',
        ],
    ];

    $file = getenv('KRNIVORO_MAIL_CONFIG') ?: null;
    $candidates = array_filter([
        $file,
        dirname(__DIR__, 2) . '/krnivoro-mail-config.php',
        __DIR__ . '/mail-config.php',
    ]);

    $fileConfig = [];
    foreach ($candidates as $path) {
        if (is_file($path) && is_readable($path)) {
            $loaded = require $path;
            if (is_array($loaded)) {
                $fileConfig = $loaded;
            }
            break;
        }
    }

    // Los valores vacíos del archivo se ignoran y se usa el valor por defecto.
    $fileConfig = array_filter($fileConfig, static function ($v) {
        return $v !== '' && $v !== null;
    });
    $config = array_merge($defaults, $fileConfig);

    $env = [
        'to_email'  => 'CONTACT_TO_EMAIL',
        'smtp_host' => 'SMTP_HOST',
        'smtp_port' => 'SMTP_PORT',
        'smtp_user' => 'SMTP_USER',
        'smtp_pass' => 'SMTP_PASS',
        'secret'    => 'CONTACT_FORM_SECRET',
    ];
    foreach ($env as $key => $var) {
        $v = getenv($var);
        if ($v !== false && $v !== '') {
            $config[$key] = $v;
        }
    }
    $config['smtp_port'] = (int)$config['smtp_port'];

    if (!filter_var($config['to_email'], FILTER_VALIDATE_EMAIL)) {
        logEvent('configuración: to_email inválido');
        respond(500, 'Error de configuración del servidor.');
    }
    if (strlen((string)$config['secret']) < 32 || strpos((string)$config['secret'], 'CAMBIAR') === 0) {
        logEvent('configuración: falta "secret" (mínimo 32 caracteres)');
        respond(500, 'Error de configuración del servidor.');
    }

    return $config;
}

function respond(int $status, string $message): void
{
    http_response_code($status);
    echo $message;
    exit;
}

/** Responde éxito a los bots para que no ajusten su comportamiento. */
function fakeSuccess(): void
{
    markTokenUsed();
    rateLimitHit(clientIp());
    usleep(random_int(300000, 900000));
    respond(200, 'OK');
}

function logEvent(string $message, array $context = []): void
{
    $ctx = $context ? ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
    error_log('[contacto.php] ' . $message . $ctx);
}

function fieldLabel(string $key): string
{
    $labels = [
        'name' => 'Nombre', 'email' => 'Email', 'phone' => 'Teléfono', 'company' => 'Empresa',
        'subject' => 'Asunto', 'message' => 'Mensaje', 'service' => 'Servicio',
        'activity' => 'Actividad', 'experience_type' => 'Tipo de experiencia',
        'protection_type' => 'Tipo de protección', 'support_type' => 'Tipo de apoyo',
        'date' => 'Fecha', 'guests' => 'Invitados',
    ];
    return $labels[$key] ?? $key;
}

/** Reglas por campo: [longitud mínima, longitud máxima, una sola línea]. */
function fieldSpecs(): array
{
    return [
        'name'            => [2, 100, true],
        'email'           => [5, 254, true],
        'phone'           => [7, 30, true],
        'company'         => [0, 150, true],
        'subject'         => [3, 150, true],
        'message'         => [10, 5000, false],
        'service'         => [1, 100, true],
        'activity'        => [1, 100, true],
        'experience_type' => [1, 100, true],
        'protection_type' => [1, 100, true],
        'support_type'    => [1, 100, true],
        'date'            => [10, 10, true],
        'guests'          => [1, 3, true],
    ];
}

/**
 * Formularios del sitio. Cada formulario envía un campo oculto "form_source"
 * con la clave correspondiente. Para agregar un formulario nuevo, añádelo aquí.
 */
function contactForms(): array
{
    $experiencias = ['Hospedaje', 'Evento', 'Spa', 'Shopping', 'Maridaje'];
    return [
        'contacto' => [
            'label'    => 'Contacto general',
            'fields'   => ['name', 'email', 'company', 'subject', 'message'],
            'required' => ['name', 'email', 'subject', 'message'],
        ],
        'outdoor' => [
            'label'    => 'KRNIVORO Outdoor',
            'fields'   => ['name', 'email', 'activity'],
            'required' => ['name', 'email', 'activity'],
            'options'  => ['activity' => ['Cacería', 'Pesca deportiva', 'Golf', 'Pádel', 'Raquetball', 'Surf', 'Snorkel']],
        ],
        'dental' => [
            'label'    => 'Dental Bernal',
            'fields'   => ['name', 'email', 'phone', 'service'],
            'required' => ['name', 'email', 'phone', 'service'],
            'options'  => ['service' => ['Implantes', 'Estética', 'Maxilofacial', 'Cursos & Mentoría']],
        ],
        'store' => [
            'label'    => 'KRNIVORO Store',
            'fields'   => ['name', 'email', 'phone', 'experience_type', 'date', 'guests'],
            'required' => ['name', 'email', 'phone', 'experience_type', 'date', 'guests'],
            'options'  => ['experience_type' => $experiencias],
        ],
        'hospedaje' => [
            'label'    => 'Hospedaje',
            'fields'   => ['name', 'email', 'phone', 'experience_type', 'date', 'guests'],
            'required' => ['name', 'email', 'phone', 'experience_type', 'date', 'guests'],
            'options'  => ['experience_type' => $experiencias],
        ],
        'doing-business' => [
            'label'    => 'Doing Business',
            'fields'   => ['name', 'email', 'phone', 'service'],
            'required' => ['name', 'email', 'phone', 'service'],
            'options'  => ['service' => ['Branding', 'Permisos', 'Supply Chain', 'Construcción', 'Estrategia Financiera', 'Seguridad', 'Aseguranzas']],
        ],
        'legal' => [
            'label'    => 'Legal Protection',
            'fields'   => ['name', 'email', 'phone', 'protection_type'],
            'required' => ['name', 'email', 'phone', 'protection_type'],
            'options'  => ['protection_type' => ['Corporativo', 'Mercantil', 'Penal', 'Internacional']],
        ],
        'transporte' => [
            'label'    => 'Transporte Ejecutivo',
            'fields'   => ['name', 'email', 'phone', 'service'],
            'required' => ['name', 'email', 'phone', 'service'],
            'options'  => ['service' => ['Transporte terrestre', 'Jet privado', 'Seguridad']],
        ],
        'medicina' => [
            'label'    => 'Medicina Premium',
            'fields'   => ['name', 'email', 'phone', 'service'],
            'required' => ['name', 'email', 'phone', 'service'],
            'options'  => ['service' => [
                'Terapia Regenerativa', 'Cámaras Hiperbáricas', 'Sauna de Luz Roja', 'Sueros IV Vitaminados',
                'Medicina del Dolor', 'Nutrición y Diabetes', 'Suplementación Alimenticia', 'Gym y Coaching', 'Neurología',
            ]],
        ],
        'sos' => [
            'label'    => 'SOS KRNIVORO',
            'fields'   => ['name', 'email', 'phone', 'support_type'],
            'required' => ['name', 'email', 'phone', 'support_type'],
            'options'  => ['support_type' => ['Psicología', 'Rehabilitación', 'Coaching', 'Continuidad empresarial']],
        ],
    ];
}

/** Normaliza texto: quita bytes nulos, caracteres de control y (si aplica) saltos de línea. */
function cleanText(string $value, bool $singleLine): string
{
    $value = str_replace("\0", '', $value);
    $value = str_replace(["\r\n", "\r"], "\n", $value);
    if ($singleLine) {
        // Evita inyección de cabeceras: ningún CR/LF en campos de una línea.
        $value = preg_replace('/[\n\t]+/u', ' ', $value) ?? '';
    }
    // Elimina caracteres de control excepto \n y \t
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
    return trim($value);
}

function isAllowedOrigin(array $allowedHosts): bool
{
    $source = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
    if ($source === '' || $source === 'null') {
        return false;
    }
    $host = parse_url($source, PHP_URL_HOST);
    if (!is_string($host)) {
        return false;
    }
    return in_array(strtolower($host), array_map('strtolower', $allowedHosts), true);
}

function clientIp(): string
{
    // Solo REMOTE_ADDR: X-Forwarded-For lo controla el cliente y es falsificable.
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
}

// --- Token HMAC con marca de tiempo ----------------------------------------

function createToken(string $secret): string
{
    $payload = time() . '.' . bin2hex(random_bytes(8));
    $sig = hash_hmac('sha256', $payload, $secret);
    return $payload . '.' . $sig;
}

/** @return true|string true si es válido, o el motivo del rechazo. */
function verifyToken(string $token, string $secret, int $minSeconds, int $maxSeconds)
{
    $parts = explode('.', $token);
    if (count($parts) !== 3 || !ctype_digit($parts[0]) || !ctype_xdigit($parts[1]) || !ctype_xdigit($parts[2])) {
        return 'formato';
    }
    [$ts, $nonce, $sig] = $parts;
    $expected = hash_hmac('sha256', $ts . '.' . $nonce, $secret);
    if (!hash_equals($expected, $sig)) {
        return 'firma';
    }
    $age = time() - (int)$ts;
    if ($age < $minSeconds) {
        return 'demasiado rápido';
    }
    if ($age > $maxSeconds) {
        return 'expirado';
    }
    if (nonceUsed($nonce, $maxSeconds)) {
        return 'reutilizado';
    }
    return true;
}

/**
 * Evita reutilizar el mismo token (replay). El token se marca como usado solo
 * cuando el mensaje se envía (o se descarta como spam), para que el usuario
 * pueda corregir errores de validación sin tener que recargar la página.
 */
function nonceFile(string $nonce): string
{
    return storageDir() . '/nonce_' . hash('sha256', $nonce);
}

function nonceUsed(string $nonce, int $ttl): bool
{
    $file = nonceFile($nonce);
    return is_file($file) && (time() - (int)filemtime($file)) < $ttl;
}

function markTokenUsed(): void
{
    $parts = explode('.', (string)($_POST['form_token'] ?? ''));
    if (count($parts) === 3 && ctype_xdigit($parts[1])) {
        @file_put_contents(nonceFile($parts[1]), '1', LOCK_EX);
    }
}

// --- Rate limiting ----------------------------------------------------------

function storageDir(): string
{
    static $dir = null;
    if ($dir === null) {
        $dir = rtrim(sys_get_temp_dir(), '/\\') . '/krnivoro_contact';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        // Limpieza ocasional de archivos viejos (1 de cada 50 peticiones)
        if (random_int(1, 50) === 1) {
            foreach (glob($dir . '/*') ?: [] as $f) {
                if (is_file($f) && time() - (int)filemtime($f) > 86400) {
                    @unlink($f);
                }
            }
        }
    }
    return $dir;
}

function rateLimitFile(string $ip): string
{
    return storageDir() . '/rl_' . hash('sha256', $ip);
}

function rateLimitRead(string $ip, int $window): array
{
    $file = rateLimitFile($ip);
    if (!is_file($file)) {
        return [];
    }
    $raw = (string)@file_get_contents($file);
    $hits = array_filter(array_map('intval', explode(',', $raw)));
    $now = time();
    return array_values(array_filter($hits, static function (int $t) use ($now, $window) {
        return $now - $t < $window;
    }));
}

function rateLimitAllow(string $ip, int $max, int $window): bool
{
    return count(rateLimitRead($ip, $window)) < $max;
}

function rateLimitHit(string $ip): void
{
    $file = rateLimitFile($ip);
    $fh = @fopen($file, 'c+');
    if (!$fh) {
        return;
    }
    if (flock($fh, LOCK_EX)) {
        $raw = stream_get_contents($fh) ?: '';
        $now = time();
        $hits = array_filter(array_map('intval', explode(',', $raw)), static function (int $t) use ($now) {
            return $t > 0 && $now - $t < 86400;
        });
        $hits[] = $now;
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, implode(',', $hits));
        fflush($fh);
        flock($fh, LOCK_UN);
    }
    fclose($fh);
}

// --- Puntuación de spam -----------------------------------------------------

function spamScore(array $d, array $keywords, array $blockedDomains): int
{
    $score = 0;
    $all = mb_strtolower($d['name'] . ' ' . $d['company'] . ' ' . $d['subject'] . ' ' . $d['message'], 'UTF-8');

    // Enlaces en el mensaje
    $links = preg_match_all('~(https?://|www\.)~i', $d['message']);
    if ($links > 0) {
        $score += 1;
    }
    if ($links > 2) {
        $score += 3;
    }

    // Enlaces o etiquetas en campos donde no deberían existir
    foreach (['name', 'company', 'subject'] as $k) {
        if (preg_match('~(https?://|www\.|<a\s|\[url)~i', $d[$k])) {
            $score += 3;
        }
    }

    // BBCode / HTML típico de bots
    if (preg_match('~\[(url|link|img)[=\]]~i', $d['message'])) {
        $score += 4;
    }
    if (preg_match('~<\s*(a|script|iframe|img)\b~i', $d['message'])) {
        $score += 4;
    }

    // Palabras clave
    foreach ($keywords as $kw) {
        if ($kw !== '' && mb_strpos($all, mb_strtolower($kw, 'UTF-8')) !== false) {
            $score += 2;
        }
    }

    // Dominios de correo desechables
    $domain = strtolower((string)substr(strrchr($d['email'], '@') ?: '', 1));
    if (in_array($domain, $blockedDomains, true)) {
        $score += 5;
    }

    // Nombre con dígitos o demasiado "raro"
    if (preg_match('/\d{3,}/', $d['name'])) {
        $score += 2;
    }

    // Mismo texto en todos los campos o mensaje repetitivo
    if ($d['name'] !== '' && $d['name'] === $d['subject'] && $d['subject'] === $d['message']) {
        $score += 3;
    }
    if (preg_match('/(.)\1{9,}/u', $d['message'])) {
        $score += 2;
    }

    // Exceso de mayúsculas
    $letters = preg_replace('/[^\p{L}]/u', '', $d['message']) ?? '';
    $upper = preg_replace('/[^\p{Lu}]/u', '', $d['message']) ?? '';
    if (mb_strlen($letters) > 30 && mb_strlen($upper) / mb_strlen($letters) > 0.7) {
        $score += 2;
    }

    // Mensaje mayormente en alfabetos no latinos (cirílico, CJK) en sitio en español
    $nonLatin = preg_match_all('/[\p{Cyrillic}\p{Han}\p{Hangul}\p{Thai}]/u', $d['message']);
    if (mb_strlen($letters) > 0 && $nonLatin / mb_strlen($letters) > 0.3) {
        $score += 3;
    }

    return $score;
}

// --- Envío -----------------------------------------------------------------

function sendMail(array $c, array $form, array $d, string $ip): bool
{
    $base = dirname(__DIR__) . '/assets/vendor/PHPMailer/src/';
    foreach (['Exception.php', 'PHPMailer.php', 'SMTP.php'] as $f) {
        if (!is_file($base . $f)) {
            logEvent('PHPMailer no encontrado en ' . $base);
            return false;
        }
        require_once $base . $f;
    }

    $e = static function (string $s): string {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    };

    $date = date('Y-m-d H:i:s');
    $rowsHtml = '<tr><td><strong>Formulario:</strong></td><td>' . $e($form['label']) . '</td></tr>';
    $rowsText = 'Formulario: ' . $form['label'] . "\n";
    foreach ($d as $key => $value) {
        if ($key === 'message' || $value === '') {
            continue;
        }
        $rowsHtml .= '<tr><td><strong>' . $e(fieldLabel($key)) . ':</strong></td><td>' . $e($value) . '</td></tr>';
        $rowsText .= fieldLabel($key) . ': ' . $value . "\n";
    }

    $message = $d['message'] ?? '';
    $html = '<!DOCTYPE html><html><body style="font-family:Arial,sans-serif;font-size:14px;color:#222">'
        . '<h2 style="margin:0 0 12px">Nuevo mensaje desde el sitio web</h2>'
        . '<table cellpadding="6" style="border-collapse:collapse">' . $rowsHtml . '</table>'
        . ($message !== ''
            ? '<p><strong>Mensaje:</strong></p><div style="border-left:3px solid #ccc;padding-left:10px">' . nl2br($e($message)) . '</div>'
            : '')
        . '<hr><p style="font-size:12px;color:#888">Enviado: ' . $e($date) . ' · IP: ' . $e($ip) . '</p>'
        . '</body></html>';

    $text = "Nuevo mensaje desde el sitio web\n\n" . $rowsText
        . ($message !== '' ? "\nMensaje:\n{$message}\n" : '')
        . "\n---\nEnviado: {$date} · IP: {$ip}\n";

    $subject = ($d['subject'] ?? '') !== '' ? $d['subject'] : $form['label'] . ' - ' . $d['name'];

    try {
        $mail = new PHPMailer\PHPMailer\PHPMailer(true);
        $mail->CharSet = 'UTF-8';
        $mail->Encoding = 'base64';
        $mail->isSMTP();
        $mail->SMTPDebug = 0;
        $mail->Host = (string)$c['smtp_host'];
        $mail->Port = (int)$c['smtp_port'];
        $mail->SMTPAuth = true;
        $mail->SMTPSecure = (string)$c['smtp_secure'];
        $mail->Username = (string)$c['smtp_user'];
        $mail->Password = (string)$c['smtp_pass'];
        $mail->Timeout = 15;

        // El remitente siempre es nuestra cuenta (SPF/DKIM); el usuario va en Reply-To.
        $mail->setFrom((string)$c['from_email'], (string)$c['from_name']);
        $mail->addAddress((string)$c['to_email'], (string)$c['to_name']);
        $mail->addReplyTo($d['email'], $d['name']);

        $mail->Subject = $c['subject_prefix'] . $subject;
        $mail->isHTML(true);
        $mail->Body = $html;
        $mail->AltBody = $text;

        $mail->send();
        return true;
    } catch (\Throwable $ex) {
        logEvent('error al enviar: ' . $ex->getMessage());
        return false;
    }
}
