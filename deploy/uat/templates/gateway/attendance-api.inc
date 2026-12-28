# SIG TAMS API (FastCGI to Laravel). In attendance.inc, and alone on the old names sigtams-<DOMAIN>
# and sigtime-<DOMAIN>, so kiosk tablets set up with them keep working.
location /attendance/api/ {
    set $attendance_api attendance-api:9000;
    client_max_body_size 64k;
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME /var/www/html/public/index.php;
    fastcgi_param SCRIPT_NAME /index.php;
    fastcgi_param HTTPS on;
    fastcgi_param HTTP_PROXY "";
    fastcgi_read_timeout 30s;
    fastcgi_pass $attendance_api;
    # Photo uploads: up to 600 KB (a web clock-in sends two photos, 1.1.25).
    location ~ ^/attendance/api/v1/(registrations|people/[A-Za-z0-9._-]+/photo|me/clock)$ {
        set $attendance_api attendance-api:9000;
        client_max_body_size 600k;
        fastcgi_pass $attendance_api;
    }
    # SIG Applications: an application with its logo, up to 512 KB before encoding (1.1.31).
    location ~ ^/attendance/api/v1/sig-applications(/[0-9]+)?$ {
        set $attendance_api attendance-api:9000;
        client_max_body_size 750k;
        fastcgi_pass $attendance_api;
    }
    # Kiosk tablet app: batches of card clock-ins, each with a photo.
    location = /attendance/api/v1/card-clock-ins {
        set $attendance_api attendance-api:9000;
        client_max_body_size 4m;
        fastcgi_pass $attendance_api;
    }
    # Absence reasons with documents.
    location ~ ^/attendance/api/v1/absence-reasons(/[0-9]+/documents)?$ {
        set $attendance_api attendance-api:9000;
        client_max_body_size 8m;
        fastcgi_pass $attendance_api;
    }
}
# "Get SIG Identity" (1.1.23): the APK, sent only when the API says so (X-Accel-Redirect from
# /attendance/api/v1/wallet-app/SIG-Identity.apk), so the admin setting can turn it off.
location = /_sig-wallet/SIG-Identity.apk {
    internal;
    alias /usr/share/nginx/sig-wallet/SIG-Identity.apk;
    # Its Content-Type comes from the API's answer.
    add_header Content-Disposition 'attachment; filename="SIG-Identity.apk"' always;
    add_header X-Content-Type-Options nosniff always;
    add_header Cache-Control no-store always;
}
