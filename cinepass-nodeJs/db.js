const mysql = require('mysql2/promise');

const db = mysql.createPool({
  host: 'localhost',
  user: 'root',
  password: '', // sesuaikan password MySQL/MariaDB kamu
  database: 'cinepass_db',
  waitForConnections: true,
  connectionLimit: 10
});

module.exports = db;
