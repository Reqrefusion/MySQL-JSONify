# MySQL-JSONify

MySQL veritabanınızı, web sitenizin veya mobil uygulamanızın kullanabileceği
bir JSON API'ye çevirir. Yanında kayıtları görüp düzenleyebileceğiniz bir
yönetim ekranı vardır.

## Kurulum

```
php tools/setup.php
php -S 127.0.0.1:8000
```

İlk komut veritabanı bilgilerinizi sorar ve ayar dosyasını yazar. Sonra
tarayıcıda `http://127.0.0.1:8000/index.php` adresini açıp giriş yapın.

## Sık kullanılan istekler

| İstek | Ne yapar |
| --- | --- |
| `GET api.php/products` | kayıtları listeler |
| `GET api.php/products/5` | 5 numaralı kaydı getirir |
| `GET api.php/products?search=laptop` | her sütunda arar |
| `GET api.php/products?where[price][gt]=500` | fiyatı 500'den büyük olanlar |
| `POST api.php/login` | giriş yapar, token verir |
| `POST api.php/products` | yeni kayıt ekler |
| `PATCH api.php/products/5` | kaydı değiştirir |
| `DELETE api.php/products/5` | kaydı siler |

Token'ı isteklerde `Authorization: Bearer <token>` başlığıyla gönderin.

## Yetkiler

Her kullanıcının bir seviyesi vardır. Sayı küçüldükçe yetki artar, 0
yöneticidir. Hangi tabloda ne için hangi seviyenin gerektiği `details.php`
içinde yazar. Ayrıntılar: [README.md](README.md)
