# inTusell Bağlayıcıları

[English version](README.en.md)

> **Önemli:** Bu bileşenler **bir inTusell hesabı gerektirir.** inTusell'e
> kayıtlı değilseniz modül tek başına bir işe yaramaz; mağazanızı inTusell
> hesabınıza bağlamak için tasarlanmıştır. Hesap: <https://intusell.com>

Bu depo, e-ticaret mağazalarını inTusell'e bağlayan mağaza tarafı bileşenleri
içerir. inTusell; WhatsApp, Instagram ve web sohbetinden gelen müşteri sorularını
mağaza verisiyle yanıtlayan bir yapay zeka satış asistanıdır.

| Klasör                         | İçerik                         | Mağazaya kod kurulur mu?                    |
| ------------------------------ | ------------------------------ | ------------------------------------------- |
| `prestashop/intusellconnector` | PrestaShop modülü (PHP), 1.11.0 | Evet — modül zip olarak yüklenir            |
| `ticimax/`                     | Yalnız bağlantı kılavuzu       | Hayır — Ticimax tarafında kurulacak kod yok |

Ticimax için bkz. [ticimax/README.md](ticimax/README.md).

## PrestaShop modülü ne yapar?

1. **Tek tıkla bağlantı.** Mağazanın webservice özelliğini açar, inTusell için
   gereken izinlerle bir webservice anahtarı üretir ve bu anahtarı sunucudan
   sunucuya inTusell'e devreder. Yöneticinin anahtar kopyalaması gerekmez;
   bağlantı inTusell panelinde tek onayla tamamlanır.
2. **Sipariş durumu bildirimi.** Bir siparişin durumu değiştiğinde
   (`actionOrderStatusPostUpdate`) inTusell'e imzalı bir bildirim gönderir.
   Böylece müşteriye kargo/teslimat bilgisi saatler sonra değil, hemen gider.
3. **Hazır sepet bağlantısı.** Kartla ödemek isteyen müşteriye, ürünü sepette
   (ve mağazanın tanıdığı müşteride kayıtlı adresi dolu) bir bağlantı verilir.
   Sipariş ve ödeme mağazanın kendi ödeme adımında, mağazanın kendi ödeme
   sağlayıcılarıyla yapılır. Modül ekranından kapatılabilir.
4. **Mağaza içinden sipariş açma.** inTusell'in imzalı isteğiyle, sahte ödeme
   satırı oluşturmadan mağazanın kendi akışında sipariş açar. Aynı istek iki
   kez sipariş açamaz (tek kullanımlık nonce defteri).
5. **İmzalı sağlık ve katalog uçları.** PHP/PrestaShop sürümünü ve ürün ↔ kargo
   taşıyıcısı eşlemesini (webservice'in vermediği bilgi) salt okur olarak döner.

## Gereksinimler

- Bir **inTusell hesabı** (yukarıya bakın).
- PrestaShop **1.7.6.0** ve üzeri (modül başlığı 1.7.6 – 8.x uyumluluğu beyan eder).
- PHP **7.2.5 – 8.1** (kaynakta PHP 8.0'a özgü sözdizimi yoktur).
- PHP **cURL** eklentisi (tek tık bağlantı ve sipariş durumu bildirimi için).
- Mağaza herkese açık bir **https** adresinde olmalı.

## Kurulum

1. Modül paketini indirin:
   <https://intusell.com/downloads/intusell-prestashop-connector.zip>
   — ya da bu depodaki `prestashop/intusellconnector` klasörünü
   `intusellconnector.zip` olarak paketleyin (zip'in kökünde
   `intusellconnector/` klasörü olmalı):

   ```sh
   cd prestashop && zip -r ../intusellconnector.zip intusellconnector
   ```

2. PrestaShop yönetim paneli → **Modüller → Modül Yöneticisi → Modül yükle**;
   zip'i seçin.
3. Modülün **Yapılandır** ekranını açın. Modül webservice'i açar ve anahtarı
   hazırlar; ekranda "PrestaShop webservice: Açık", anahtar ve izin sayısı
   görünmelidir. Görünmüyorsa **Yeniden yapılandır**'a basın.
4. **inTusell'e Bağlan**'a basın; açılan inTusell panelinde (hesabınızla giriş
   yaparak) isteği onaylayın.

### Elle kurulum (modülsüz) ve webservice izinleri

Modül anahtarı ve izinleri kendisi yazar. Elle kurmak isterseniz:
**Gelişmiş Parametreler → Webservice** sayfasında webservice'i açın, bir anahtar
üretin ve aşağıdaki izinleri verin.

- **Okuma (GET):** products, combinations, stock_availables, orders, customers,
  addresses, order_carriers, carriers, order_states, order_details,
  order_histories, order_payments, countries, states, configurations,
  currencies, carts, messages, customer_threads, customer_messages, contacts,
  content_management_system, stores, order_invoices, categories,
  manufacturers, taxes, tax_rules, image_types, product_option_values,
  product_options, product_features, product_feature_values.
- **Yazma:** stock_availables (PUT), addresses (POST, PUT), orders (POST, PUT),
  order_histories (POST), messages (POST), customer_threads (POST),
  customer_messages (POST), customers (POST), carts (POST).

Kesin liste kaynakta: `Intusellconnector::$readResources` ve `$writeResources`.

## Güvenlik modeli (kısa)

- **Tek sır mağazanın webservice anahtarıdır.** Modül ile inTusell arasındaki
  her imzalı kanal bu anahtardan amaca özel etiketle türetilen ayrı bir anahtar
  kullanır (HMAC-SHA256; etiketler: `intusell-prefilled-checkout-v1`,
  `intusell-order-status-v1`, `intusell-health-v1`, `intusell-catalog-v1`).
  Etiketler gizli değildir; güvenlik anahtarın gizliliğine dayanır.
- İmzalar sabit zamanlı karşılaştırılır (`hash_equals`), imza JSON çözülmeden
  önce doğrulanır, her jetonda zorunlu son kullanma (`exp`) vardır.
- Sipariş durumu bildirimi zaman damgasını da imzalar; inTusell ±300 saniye
  dışındaki isteği reddeder.
- Anahtar tarayıcıdan geçmez; tek tık bağlantıda anahtar şifreli ve 10 dakika
  ömürlü bir jetonla taşınır.
- Anahtarın ele geçtiğinden şüpheleniyorsanız modül ekranında **Anahtarı
  yenile**'ye basın; eski anahtar hemen geçersiz olur.

Ayrıntı ve güvenlik açığı bildirimi: [SECURITY.md](SECURITY.md).

## Destek

- Genel destek: hi@intusell.com
- Güvenlik bildirimi: [SECURITY.md](SECURITY.md)
- Katkı: [CONTRIBUTING.md](CONTRIBUTING.md)

## Lisans

Kaynak kod [Academic Free License v3.0](LICENSE) (AFL-3.0) ile lisanslıdır.
"inTusell" adı ve logo lisans kapsamı dışındadır: [TRADEMARKS.md](TRADEMARKS.md).
