// RestClient: the ONLY place that calls fetch().
//
//   RestClient.get('channels').then(function (channels) { ... });
//   RestClient.post('messages', { channel_id: 1, message_text: 'Hi' }).then(...).catch(Utils.showError);
//
// - sends and receives JSON
// - adds "Authorization: Bearer <token>" to every request
// - 401 -> token missing/invalid/expired -> back to the login page
// - 403 -> shows the "not allowed" message
// Every method returns a Promise: resolved with the JSON data, rejected with an ApiError.

class ApiError extends Error {
  constructor(message, status, details, handled) {
    super(message);
    this.status = status;          // HTTP status (0 = server not reachable)
    this.details = details || {};  // field errors from the backend: { email: "..." }
    this.handled = handled === true; // true = RestClient already showed a message
  }
}

const RestClient = {
  request: async function (method, path, data) {
    const headers = { Accept: 'application/json' };
    if (data !== undefined) {
      headers['Content-Type'] = 'application/json';
    }
    const token = Auth.getToken();
    if (token) {
      headers.Authorization = 'Bearer ' + token;
    }

    let response;
    try {
      response = await fetch(Config.API_BASE_URL + path, {
        method: method,
        headers: headers,
        body: data !== undefined ? JSON.stringify(data) : undefined
      });
    } catch (networkError) {
      throw new ApiError('Cannot reach the server. Is Apache running?', 0);
    }

    const body = await response.json().catch(function () { return null; });
    if (response.ok) {
      return body;
    }

    const message = (body && body.error) || 'Unexpected error (' + response.status + ').';
    const details = body && body.details;

    // 401 on a normal request means the session is over. On the login form it means "wrong password".
    if (response.status === 401 && path !== 'auth/login') {
      Auth.clear();
      Utils.toast('Your session has expired. Please log in again.', 'warning');
      window.location.hash = '#/login';
      throw new ApiError(message, 401, details, true);
    }
    // A temporary password blocks every route except the profile: send the user there to choose a new one
    if (response.status === 403 && message === 'You must change your temporary password first') {
      if (window.location.hash !== '#/profile') { // every call on the page gets this 403: say it once
        Utils.toast('Please choose a new password to continue.', 'warning');
        window.location.hash = '#/profile';
      }
      throw new ApiError(message, 403, details, true);
    }
    if (response.status === 403) {
      Utils.toast(message, 'danger');
      throw new ApiError(message, 403, details, true);
    }
    throw new ApiError(message, response.status, details);
  },

  get: function (path) {
    return RestClient.request('GET', path);
  },
  post: function (path, data) {
    return RestClient.request('POST', path, data);
  },
  put: function (path, data) {
    return RestClient.request('PUT', path, data);
  },
  delete: function (path) {
    return RestClient.request('DELETE', path);
  }
};
