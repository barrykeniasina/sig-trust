# SIG TAMS: API (FastCGI to Laravel) and web app.
location = / { return 302 /attendance/; }
location = /attendance { return 301 /attendance/; }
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
    # Photo uploads: up to 600 KB.
    location ~ ^/attendance/api/v1/(registrations|people/[A-Za-z0-9._-]+/photo)$ {
        set $attendance_api attendance-api:9000;
        client_max_body_size 600k;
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
location /attendance/ {
    set $attendance_web attendance-web:8000;
    proxy_pass http://$attendance_web;
    add_header Content-Security-Policy "default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'" always;
    add_header X-Content-Type-Options nosniff always;
    add_header Referrer-Policy no-referrer always;
}
