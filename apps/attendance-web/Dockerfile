# SIG Workforce web app: static React build served by nginx under /attendance/.
FROM node:22-alpine AS build
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY . .
ARG ENV_NAME=Development
ENV VITE_ENV_NAME=$ENV_NAME
RUN npm run build

FROM nginx:stable-alpine
COPY nginx.conf /etc/nginx/conf.d/default.conf
COPY --from=build /app/dist /usr/share/nginx/html/attendance
EXPOSE 8000
