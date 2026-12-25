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

## İlişkili tablolar

İlişkiler veritabanındaki yabancı anahtarlardan kendiliğinden okunur.

- Bağımsız iki şey arasında **ilişki tablosu** olur (`user_roles`,
  `product_categories`); iki tarafta da isim listesi olarak görünür.
- Başka bir kayıt olmadan var olamayan veri (`prices`), bağlantıyı kendi içinde
  taşır ve o kaydın bir alanı gibi görünür.

## Yetkiler

İzinler de aynı ilişki tablosu düzenindedir. Kural yoksa izin de yoktur.

- `resources`: bölümler
- `fields`: bölüme bağlı alanlar
- `permissions`: bir alan için görme, ekleme, değiştirme, silme kuralı
- `role_permissions`: kuralın hangi rollerde olduğu
- `user_permissions`: kuralın hangi kullanıcılarda olduğu

Yönetim ekranında bunlar tek formdur. Her işlem `no` (yok), `own`
(yalnız kendi kayıtları), `all` (hepsi) ya da boş (bu kural karışmıyor).
Kullanıcının kuralı rolününkinden önce gelir; birden fazla rol varsa en geniş
izin geçerlidir.

## Kayıt geçmişi

API üzerinden yapılan her ekleme, değiştirme ve silme `logs` tablosuna
yazılır: kim, ne zaman, hangi tablo ve kayıt, eski ve yeni değer. Şifreler
`***` olarak görünür. Doğrudan veritabanında yapılan değişiklikler yazılmaz.

Ayrıntılar: [README.md](README.md)
