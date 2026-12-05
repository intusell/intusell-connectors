# Ticimax — inTusell bağlantı kılavuzu

> **Bir inTusell hesabı gerektirir.** Bu kılavuz, mevcut bir inTusell hesabına
> Ticimax mağazası bağlamayı anlatır. Hesap: <https://intusell.com>

**Ticimax tarafında kurulacak bir modül ya da kod yoktur.** Bağlantı tamamen
inTusell sunucusundan, Ticimax'ın SOAP web servisine yapılan çağrılarla kurulur.
Bu yüzden bu klasörde kod bulunmaz.

## Mağaza sahibinin yaptığı

1. **Ticimax panelinde yetki kodu oluşturun.** Ticimax Yönetim Paneli →
   **Ayarlar → WS Yetki Kodu Yönetimi** sayfasından bir Web Servis Yetki Kodu
   (UyeKodu) oluşturup kopyalayın. Menü adları pakete göre değişebilir; kodu
   bulamazsanız Ticimax destekten "web servis yetki kodu (UyeKodu)" isteyin.
2. **inTusell'de Ticimax kartını açın.** inTusell → **Mağaza Bağlantıları** →
   Ticimax kartında **Bağlan**. **Mağaza URL** alanına sitenin ana adresini
   yazın (`https://…`, sonuna `/Servis` eklemeden).
3. **Kodu yapıştırın.** **Web Servis Yetki Kodu** alanına kodu yapıştırıp
   **Bağlan ve Senkronize Et**'e basın.

Mağaza sahibi Ticimax paneline **webhook adresi girmez**. Ana yol, yaklaşık 15
dakikada bir yapılan durum yoklamasıdır. Sipariş olayı webhook'u ise varsayılan
olarak **kapalıdır**; yalnız özellik bayrağı açılan hesaplarda inTusell
tarafından Ticimax'a kaydedilir ve adres her entegrasyon için rastgele bir yol
jetonu ve rastgele Basic kimlik bilgisiyle korunur.

## inTusell yetki koduyla ne yapar?

**Varsayılan davranış (özellik bayrakları kapalıyken):**

- Ürünleri, stok/fiyatı, siparişleri ve sipariş durumlarını **okur**.
- Ürünleri, stok ya da fiyatı **değiştirmez**; siparişlerde kayıt silmez ya da
  değiştirmez.
- Mağazaya yazdığı tek şey, müşterinin isteğiyle mağazanın destek sistemine
  açtığı **taleptir** (ör. iptal talebi, `SaveSupportTicket`); siparişi iptal
  edip etmemeye mağaza karar verir.

**Bayrakla açılan yazma (varsayılan KAPALI, hesap bazında ayrı karar):**

- **Sipariş açma.** Bayrak açık hesapta, müşteri sohbette sipariş vermek
  istediğinde inTusell mağazada üye ve adres kaydı oluşturabilir, sepet kurup
  sipariş açabilir (`SaveUye`, `SaveUyeAdres`, `CreateSepet`, `UpdateSepet`,
  `SaveSiparis`, `SetReferansNo`). Tutarlar mağaza sepetinden alınır; inTusell
  fiyat uydurmaz. Mağazada bulunmayan ürün, adres ya da ödeme yolu varsa hiçbir
  kayıt açılmaz.
- **Sipariş webhook'u.** Bayrak açık hesapta inTusell, sipariş olaylarını almak
  için mağazaya webhook kaydeder (`SaveWebhook`); kendi kayıtlarını silebilir.

Bu yetenekleri açmak ya da kapatmak inTusell tarafında hesap bazında yapılır;
varsayılan hesapta hiçbiri etkin değildir. Kullanılan SOAP işlemlerinin izinli
listesi inTusell sunucusunda sabittir; listede olmayan bir işlem çağrılamaz.

## Yetki kodunu iptal etmek

Kodu Ticimax panelinde iptal ettiğinizde inTusell'in mağazaya erişimi hemen
kesilir. Yeniden bağlanmak için adımları yeni bir kodla tekrarlayın.

## Güvenlik duvarı

Mağazanın önünde Cloudflare benzeri bir koruma varsa, mağazanın **`/Servis/`**
yolunun sınama sayfasından ve bot korumasından muaf tutulması gerekir; sitenin
geri kalanı korumada kalabilir.

## Destek ve lisans

Destek: hi@intusell.com · Güvenlik: [../SECURITY.md](../SECURITY.md) · Lisans:
[AFL-3.0](../LICENSE) (ad ve logo kapsam dışı: [../TRADEMARKS.md](../TRADEMARKS.md)).
