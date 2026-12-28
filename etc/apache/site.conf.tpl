# Managed by siteanvil. Do not edit by hand; changes are lost.
# Site: {{slug}} (PHP {{php}}, PHP-FPM pool socket {{socket}})
<VirtualHost *:80>
    ServerName {{domain}}
    DocumentRoot {{path}}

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

    # Logs live in the site folder, next to the WordPress files.
    ErrorLog {{path}}/logs/error.log
    CustomLog {{path}}/logs/access.log combined

    # The log folder is inside the web root. Keep it off the browser.
    <Directory {{path}}/logs>
        Require all denied
    </Directory>
</VirtualHost>
{{ssl_vhost}}