/*
 * Cliente de datos de CengiSalas sobre la API PHP/MySQL del portal (cengisalas/api/).
 * Reemplaza a supabase-js con la misma interfaz que usa el resto del JS:
 *   window.supabase.createClient() -> { rpc, from().select().order().eq().single(), auth, channel, removeChannel }
 * Las respuestas siguen la forma { data, error } de Supabase. La identidad es la sesión del
 * portal (cookie), no un token en el navegador. Realtime se sustituye por consultas periódicas.
 */
(function () {
  'use strict';
  var script = document.currentScript;
  var API = new URL('../../../api/index.php', script ? script.src : location.href).href;

  function call(body) {
    return fetch(API, {
      method: 'POST',
      credentials: 'same-origin',
      cache: 'no-store',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify(body)
    }).then(function (response) {
      return response.json().catch(function () { return {}; }).then(function (json) {
        if (!response.ok || json.error) {
          var message = (json.error && json.error.message) || 'No fue posible completar la operación.';
          return { data: null, error: { message: message, status: response.status, code: response.status === 401 || response.status === 403 ? '42501' : '' } };
        }
        return { data: json.data === undefined ? null : json.data, error: null };
      });
    }).catch(function () {
      return { data: null, error: { message: 'No fue posible conectar con el servicio. Verifica tu conexión.', status: 0 } };
    });
  }

  function query(table) {
    var single = false;
    var builder = {
      select: function () { return builder; },
      order: function () { return builder; },
      eq: function () { return builder; },
      in: function () { return builder; },
      limit: function () { return builder; },
      single: function () { single = true; return builder; },
      maybeSingle: function () { single = true; return builder; },
      then: function (resolve, reject) {
        return call({ op: 'table', name: table }).then(function (result) {
          if (single && !result.error) {
            var row = Array.isArray(result.data) ? result.data[0] || null : null;
            return row ? { data: row, error: null } : { data: null, error: { message: 'No se encontró el registro.' } };
          }
          return result;
        }).then(resolve, reject);
      }
    };
    return builder;
  }

  function me() {
    return call({ op: 'me' }).then(function (result) {
      var user = result.data ? { id: String(result.data.id), email: result.data.email } : null;
      return { user: user, error: result.error };
    });
  }

  var portalOnly = { message: 'El acceso a CengiSalas se hace desde el portal de Módulos.' };

  var auth = {
    getUser: function () { return me().then(function (r) { return { data: { user: r.user }, error: r.error }; }); },
    getSession: function () { return me().then(function (r) { return { data: { session: r.user ? { user: r.user } : null }, error: r.error }; }); },
    setSession: function () {
      return me().then(function (r) {
        return r.user ? { data: { user: r.user, session: { user: r.user } }, error: null } : { data: { user: null, session: null }, error: r.error || portalOnly };
      });
    },
    signOut: function () { return Promise.resolve({ error: null }); },
    signInWithPassword: function () { return Promise.resolve({ data: null, error: portalOnly }); },
    signUp: function () { return Promise.resolve({ data: null, error: portalOnly }); },
    onAuthStateChange: function () { return { data: { subscription: { unsubscribe: function () {} } } }; }
  };

  /* Sustituto de Realtime: consulta board_events cada pocos segundos. */
  function channel() {
    var handlers = [];
    var timer = null;
    var last = null;
    var stopped = false;
    var ch = {
      on: function (_type, _filter, callback) { handlers.push(callback); return ch; },
      subscribe: function (statusCallback) {
        call({ op: 'events' }).then(function (result) {
          if (stopped) return;
          if (result.error) { if (statusCallback) statusCallback('CHANNEL_ERROR'); }
          else { last = result.data.last; if (statusCallback) statusCallback('SUBSCRIBED'); }
          timer = setInterval(poll, 5000);
        });
        function poll() {
          if (stopped || document.hidden) return;
          call(last === null ? { op: 'events' } : { op: 'events', after: last }).then(function (result) {
            if (stopped) return;
            if (result.error) { if (statusCallback) statusCallback('CHANNEL_ERROR'); return; }
            if (last === null) { last = result.data.last; if (statusCallback) statusCallback('SUBSCRIBED'); return; }
            last = result.data.last;
            (result.data.events || []).forEach(function (event) {
              handlers.forEach(function (handler) { try { handler({ new: event }); } catch (e) { console.warn(e); } });
            });
          });
        }
        return ch;
      },
      unsubscribe: function () { stopped = true; clearInterval(timer); return Promise.resolve('ok'); }
    };
    return ch;
  }

  var client = {
    rpc: function (name, args) { return call({ op: 'rpc', name: name, args: args || {} }); },
    from: query,
    auth: auth,
    channel: channel,
    removeChannel: function (ch) { return ch && ch.unsubscribe ? ch.unsubscribe() : Promise.resolve('ok'); }
  };

  window.SALAFLOW_SUPABASE = window.SALAFLOW_SUPABASE || {};
  window.supabase = { createClient: function () { return client; } };
})();
