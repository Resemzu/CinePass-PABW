const db = require('../db');

function parseCookies(cookieHeader) {
  const cookies = {};
  if (!cookieHeader) return cookies;
  cookieHeader.split(';').forEach(pair => {
    const idx = pair.indexOf('=');
    if (idx === -1) return;
    const key = pair.slice(0, idx).trim();
    const val = decodeURIComponent(pair.slice(idx + 1).trim());
    cookies[key] = val;
  });
  return cookies;
}

// Memuat session aktif dari database MySQL berdasarkan cookie HttpOnly cp_session
async function attachSession(req, res, next) {
  try {
    const cookies = parseCookies(req.headers.cookie);
    const token = cookies.cp_session;
    req.session = null;
    req.sessionToken = null;

    if (token) {
      const [rows] = await db.query(
        `SELECT token, user_id, role, nama, email, expired_at,
                (kartu_identitas IS NOT NULL AND kartu_identitas != '') AS has_kartu
         FROM t_sessions
         WHERE token = ? AND expired_at > NOW()
         LIMIT 1`,
        [token]
      );
      if (rows.length > 0) {
        req.session = rows[0];
        req.sessionToken = token;
      }
    }
    next();
  } catch (err) {
    next(err);
  }
}

// Guard untuk halaman HTML
function requirePageRole(allowedRoles, redirectUrl) {
  return (req, res, next) => {
    if (!req.session || !allowedRoles.includes(req.session.role)) {
      return res.redirect(redirectUrl);
    }
    next();
  };
}

// Guard untuk endpoint JSON REST API
function requireApiRole(allowedRoles) {
  return (req, res, next) => {
    if (!req.session) {
      return res.status(401).json({ error: 'Silakan login terlebih dahulu.' });
    }
    if (!allowedRoles.includes(req.session.role)) {
      return res.status(403).json({ error: 'Akses ditolak untuk peran Anda.' });
    }
    next();
  };
}

module.exports = { parseCookies, attachSession, requirePageRole, requireApiRole };
