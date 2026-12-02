<?php
/**
 * Plantilla de configuración para forms/contacto.php
 *
 * 1. Copia este archivo como "krnivoro-mail-config.php" UN NIVEL ARRIBA de la
 *    carpeta pública del sitio (p. ej. /home/usuario/krnivoro-mail-config.php
 *    si el sitio vive en /home/usuario/public_html).
 *    Alternativa: cópialo como forms/mail-config.php (está en .gitignore).
 * 2. Rellena los valores reales. NUNCA subas este archivo con credenciales a git.
 * 3. Genera el secret con:  php -r "echo bin2hex(random_bytes(32));"
 *
 * Cualquier clave omitida usa el valor por defecto definido en contacto.php.
 * También puedes usar variables de entorno: CONTACT_TO_EMAIL, SMTP_HOST,
 * SMTP_PORT, SMTP_USER, SMTP_PASS, CONTACT_FORM_SECRET.
 */
return [
    // Destinatario de los mensajes del formulario
    'to_email'    => 'contacto@krnivoro.com',

    // Cuenta SMTP que envía el correo
    'smtp_host'   => 'mail.krnivoro.com',
    'smtp_port'   => 465,
    'smtp_secure' => 'ssl',
    'smtp_user'   => 'contacto@krnivoro.com',
    'smtp_pass'   => 'CAMBIAR_POR_LA_CONTRASEÑA',
    'from_email'  => 'contacto@krnivoro.com',

    // Clave para firmar los tokens anti-bot (mínimo 32 caracteres aleatorios)
    'secret'      => 'CAMBIAR_POR_UN_VALOR_ALEATORIO_DE_64_CARACTERES',

    // Dominios desde los que se acepta el formulario
    'allowed_hosts' => ['krnivoro.com', 'www.krnivoro.com'],
];
