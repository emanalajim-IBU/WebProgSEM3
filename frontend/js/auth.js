// The logged-in user on the frontend.
// The JWT is kept in localStorage and sent with every request by RestClient.
// The frontend can READ the token payload, but only the backend can VERIFY it,
// so hiding a button here is only for convenience: the backend is the real guard.
const Auth = {
  saveToken: function (token) {
    localStorage.setItem(Config.TOKEN_KEY, token);
  },

  getToken: function () {
    return localStorage.getItem(Config.TOKEN_KEY);
  },

  // The user from the token payload (middle part of the JWT), or null when there is no valid token
  getUser: function () {
    const token = Auth.getToken();
    if (!token) {
      return null;
    }
    try {
      const base64 = token.split('.')[1].replace(/-/g, '+').replace(/_/g, '/');
      const bytes = Uint8Array.from(atob(base64), function (c) { return c.charCodeAt(0); });
      const payload = JSON.parse(new TextDecoder().decode(bytes)); // UTF-8 safe (č, ć, ž...)
      if (!payload.exp || payload.exp * 1000 < Date.now()) {
        Auth.clear(); // expired
        return null;
      }
      return payload.user;
    } catch (error) {
      Auth.clear(); // not a JWT
      return null;
    }
  },

  isLoggedIn: function () {
    return Auth.getUser() !== null;
  },

  isAdmin: function () {
    const user = Auth.getUser();
    return user !== null && user.role === Config.ADMIN_ROLE;
  },

  hasRole: function (role) {
    const user = Auth.getUser();
    return user !== null && user.role === role;
  },

  isManager: function () {
    return Auth.hasRole(Config.MANAGER_ROLE);
  },

  isWorker: function () {
    return Auth.hasRole(Config.WORKER_ROLE);
  },

  isResident: function () {
    return Auth.hasRole(Config.RESIDENT_ROLE);
  },

  // Admins and building managers (the backend limits managers to their own buildings)
  isStaff: function () {
    return Auth.isAdmin() || Auth.isManager();
  },

  // Admin, or the manager of this building (buildings = the list from /buildings, which has manager_id)
  managesBuilding: function (buildings, buildingId) {
    if (Auth.isAdmin()) {
      return true;
    }
    const me = Auth.getUser();
    return Auth.isManager() && buildingId !== null && buildings.some(function (b) {
      return b.building_id === buildingId && Number(b.manager_id) === Number(me.user_id);
    });
  },

  // Is this row the current user's own (a message or maintenance request)?
  isOwner: function (userId) {
    const user = Auth.getUser();
    return user !== null && Number(user.user_id) === Number(userId);
  },

  clear: function () {
    localStorage.removeItem(Config.TOKEN_KEY);
  },

  logout: function () {
    Auth.clear();
    Utils.toast('You have been logged out.', 'info');
    window.location.hash = '#/login';
  }
};
