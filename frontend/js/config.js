// Frontend configuration.
// The backend folder sits next to the frontend folder, so the API URL is calculated from the page URL:
//   http://localhost/WebProgSEM3/frontend/  ->  http://localhost/WebProgSEM3/backend/
// The same code works locally and after deployment without editing.
const Config = {
  API_BASE_URL: window.location.origin + window.location.pathname.replace(/frontend\/.*$/, 'backend/'),
  TOKEN_KEY: 'bms_token',
  ADMIN_ROLE: 'admin',
  MANAGER_ROLE: 'manager',
  WORKER_ROLE: 'worker',
  RESIDENT_ROLE: 'resident'
};
