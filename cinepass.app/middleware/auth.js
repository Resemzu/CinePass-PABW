const jwt = require('jsonwebtoken');

const JWT_SECRET = process.env.JWT_SECRET || 'cinepass-tefa-jwt-secret-2026-ganti-di-prod';
const JWT_EXPIRES_IN = '12h';
const TOKEN_COOKIE = 'cp_token';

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

function extractToken(req) {
  // 1. Prioritaskan header Authorization: Bearer <token> (standar REST API / Postman)
  const authHeader = req.headers.authorization || '';
  if (authHeader.startsWith('Bearer ')) {
    return authHeader.slice(7).trim();
  }
  // 2. Fallback ke cookie HttpOnly cp_token (untuk akses halaman HTML di browser)
  const cookies = parseCookies(req.headers.cookie);
  return cookies[TOKEN_COOKIE] || null;
}

function attachSession(req, res, next) {
  req.session = null;
  req.sessionToken = null;

  const token = extractToken(req);
  if (!token) return next();

  try {
    const payload = jwt.verify(token, JWT_SECRET);
    req.session = {
      jti: payload.jti || null,
      user_id: payload.user_id || null,
      role: payload.role,
      nama: payload.nama || null,
      email: payload.email || null,
      has_kartu: Boolean(payload.has_kartu)
    };
    req.sessionToken = token;
  } catch {
    // Token invalid atau expired: biarkan req.session = null
    req.session = null;
    req.sessionToken = null;
  }
  next();
}

function requirePageRole(allowedRoles, redirectUrl) {
  return (req, res, next) => {
    if (!req.session || !allowedRoles.includes(req.session.role)) {
      return res.redirect(redirectUrl);
    }
    next();
  };
}

function requireApiRole(allowedRoles) {
  return (req, res, next) => {
    if (!req.session) {
      return res.status(401).json({ error: 'Token JWT tidak ada, tidak valid, atau sudah kedaluwarsa.' });
    }
    if (!allowedRoles.includes(req.session.role)) {
      return res.status(403).json({ error: 'Akses ditolak untuk peran Anda.' });
    }
    next();
  };
}

module.exports = {
  JWT_SECRET,
  JWT_EXPIRES_IN,
  TOKEN_COOKIE,
  parseCookies,
  extractToken,
  attachSession,
  requirePageRole,
  requireApiRole
};
