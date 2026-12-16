/// <reference types="vite/client" />
/** Name of this environment, shown on every screen. Set at build time (Dockerfile ARG ENV_NAME). */
export const ENV_NAME: string = import.meta.env.VITE_ENV_NAME || 'Development';
