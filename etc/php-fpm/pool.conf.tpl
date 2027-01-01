; Managed by siteanvil. Do not edit by hand; changes are lost.
; PHP-FPM pool for site {{slug}} (PHP {{php}})
[siteanvil-{{slug}}]
user = {{user}}
group = {{group}}

listen = {{socket}}
listen.owner = {{socket_owner}}
listen.group = {{socket_group}}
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

; Per-site PHP settings from SiteAnvil.
php_admin_value[memory_limit] = {{memory_limit}}
php_admin_value[max_execution_time] = {{max_execution_time}}
php_admin_value[upload_max_filesize] = {{upload_max_filesize}}
php_admin_value[post_max_size] = {{post_max_size}}
