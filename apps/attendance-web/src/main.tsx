import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter } from 'react-router-dom';
import App from './App';
// SIG AMIS look: Bootstrap 5 base, DM Sans / Plus Jakarta Sans (served from here, not Google),
// then the "Executive Slate & Ledger" theme in styles.css.
import 'bootstrap/dist/css/bootstrap.min.css';
import '@fontsource-variable/dm-sans';
import '@fontsource-variable/plus-jakarta-sans';
import './styles.css';

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <BrowserRouter basename="/attendance">
      <App />
    </BrowserRouter>
  </StrictMode>,
);
