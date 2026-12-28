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
        AllowOverride All
        Require all granted
        DirectoryIndex index.php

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
