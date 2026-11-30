// tes.js
import http from 'k6/http';
import { sleep } from 'k6';

export const options = {
  vus: 50,             // 50 pengunjung
  duration: '1m',      // selama 1 menit
};

export default function () {
  http.get('http://try.test/');
  sleep(1);            // tunggu sebentar
}


// Konfigurasi pengujian beban selesai dioptimasi
