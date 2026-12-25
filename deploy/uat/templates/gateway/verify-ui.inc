# Inji Verify web page with the SIG theme.
location /branding/ {
    alias /usr/share/nginx/sig-branding/web/;
    add_header Cache-Control "public, max-age=600";
}
location ~ ^/(favicon\.ico|favicon180\.png|favicon192\.png|favicon512\.png)$ {
    root /usr/share/nginx/sig-branding/web;
}
location / {
    set $ui verify-ui:8000;
    proxy_pass http://$ui;
    # proxy_set_header here replaces the server-level ones, so repeat them.
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-Proto https;
    proxy_set_header X-Forwarded-For $remote_addr;
    proxy_set_header Accept-Encoding "";
    sub_filter '</head>' '<link rel="stylesheet" href="/branding/sig-theme.css?v=eb38835714"></head>';
    sub_filter_once on;
}
