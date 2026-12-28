function httpError(status, message) {
  const error = new Error(message);
  error.status = status;
  return error;
}

function parseId(raw, label = 'ID') {
  const id = Number(raw);

  if (!Number.isInteger(id) || id <= 0) {
    throw httpError(400, `${label} tidak valid.`);
  }

  return id;
}

function requireFields(body, fields, message = 'Field wajib diisi.') {
  const missing = fields.filter((field) => {
    const value = body?.[field];
    return value === undefined || value === null || (typeof value === 'string' && value.trim() === '');
  });

  if (missing.length > 0) {
    throw httpError(400, message);
  }
}

function stripHarga(row, role) {
  if (role !== 'student') return row;

  const { harga_sewa, total_harga, ...rest } = row;
  return rest;
}

module.exports = { httpError, parseId, requireFields, stripHarga };
