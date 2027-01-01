# Managed by siteanvil. Do not edit by hand; changes are lost.
# HTTPS for site: {{slug}} (PHP {{php}})
<VirtualHost *:443>
    ServerName {{domain}}
    DocumentRoot {{path}}

    SSLEngine on
    SSLCertificateFile {{cert}}
    SSLCertificateKeyFile {{key}}

    <Directory {{path}}>
        Options -Indexes +FollowSymLinks
        # .htaccess files cannot change handlers, options or redirects.
        AllowOverride None
        Require all granted
        DirectoryIndex index.php

        # Fixed WordPress permalink rules. WordPress still writes .htaccess,
        # but Apache ignores it.
        RewriteEngine On
        RewriteBase /
        RewriteRule ^index\.php$ - [L]
        RewriteCond %{REQUEST_FILENAME} !-f
        RewriteCond %{REQUEST_FILENAME} !-d
        RewriteRule . /index.php [L]

        # Do not serve hidden metadata files such as .siteanvil.json or .htaccess.
        <FilesMatch "^\\.">
            Require all denied
        </FilesMatch>

        # PHP requests go to this site's own PHP-FPM pool, not to mod_php.
        <FilesMatch \.php$>
            SetHandler "proxy:unix:{{socket}}|fcgi://localhost"
        </FilesMatch>
    </Directory>

    ErrorLog {{path}}/logs/error.log
    CustomLog {{path}}/logs/access.log combined

    <Directory {{path}}/logs>
        Require all denied
    </Directory>
</VirtualHost>
