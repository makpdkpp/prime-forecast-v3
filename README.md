# Prime Forecast V3

ระบบบริหารจัดการ Sales Forecast สำหรับองค์กร

## คุณสมบัติหลัก

- **3 ระดับสิทธิ์**: Admin, Team Admin, User
- **จัดการข้อมูลการขาย**: บันทึก แก้ไข โอนย้ายระหว่างทีม
- **Master Data**: บริษัท สินค้า อุตสาหกรรม ทีม และอื่นๆ
- **ความปลอดภัย**: 2FA, Rate limiting


## เทคโนโลยี

- Laravel 12 (PHP 8.2+ พร้อม extensions ตาม Composer)
- AdminLTE 3 + Bootstrap
- MySQL/MariaDB

## การติดตั้ง

สำหรับอัปเกรดจาก V2 ให้ทำตาม [คู่มือ deploy V3](docs/v3-deployment.md) และเก็บ `.env` / `APP_KEY` เดิม

คำสั่งด้านล่างสำหรับติดตั้งใหม่เท่านั้น โดยสร้าง `.env` ให้ตรงกับ environment ก่อน

```bash
composer install
npm install && npm run build
php artisan key:generate
php artisan migrate
php artisan serve
```

## สิทธิ์ผู้ใช้งาน

| Role | สิทธิ์ |
|------|--------|
| Admin | จัดการทั้งหมด |
| Team Admin | จัดการทีมตัวเอง |
| User | จัดการข้อมูลตนเอง |

## License

MIT License
130326
