; Managed by siteanvil. Do not edit by hand; changes are lost.
; PHP-FPM pool for site {{slug}} (PHP {{php}})
[siteanvil-{{slug}}]
user = {{user}}
group = {{group}}

listen = {{socket}}
listen.owner = {{user}}
listen.group = {{group}}
listen.mode = 0660

pm = dynamic
pm.max_children = {{max_children}}
pm.start_servers = 1
pm.min_spare_servers = 1
pm.max_spare_servers = 2
pm.max_requests = 500

; PHP errors from this site go to the site log folder, next to the Apache logs.
php_admin_value[error_log] = {{path}}/logs/error.log
php_admin_flag[log_errors] = on
catch_workers_output = yes
