# Deployment pada Docker LAMP

## Opsi A — akses melalui subfolder (contoh /mikrotik-no/)
Mount seluruh proyek:
```yaml
volumes:
  - ./mikrotik-noc:/var/www/html/mikrotik-no
```

Aktifkan rewrite di image/container Apache:
```bash
a2enmod rewrite
```

Pastikan konfigurasi Apache untuk document root mengizinkan `.htaccess`:
```apache
<Directory /var/www/html>
    AllowOverride All
    Require all granted
</Directory>
```

Restart container setelah perubahan konfigurasi. Root `.htaccess` paket melakukan rewrite internal ke `/public`.

## Opsi B — VirtualHost khusus (disarankan)
Arahkan VirtualHost ke:
```apache
DocumentRoot /var/www/html/mikrotik-no/public

<Directory /var/www/html/mikrotik-no/public>
    AllowOverride All
    Require all granted
</Directory>
```
Mount seluruh proyek tetap ke `/var/www/html/mikrotik-no`, karena folder `app`, `config`, `database`, dan `storage` dibutuhkan PHP di luar webroot.

## Pemeriksaan
```bash
docker exec -it NAMA_CONTAINER apachectl -M | grep rewrite
docker exec -it NAMA_CONTAINER apachectl -S
docker exec -it NAMA_CONTAINER ls -la /var/www/html/mikrotik-no/public
docker logs --tail=100 NAMA_CONTAINER
```
Jika masih 403, periksa error log Apache, izin traversal direktori host/container, `AllowOverride`, dan aturan reverse proxy. Jangan mengatasi 403 dengan `chmod -R 777`.
