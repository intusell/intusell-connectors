# Katkı / Contributing

## Türkçe

- Hata bildirimi ve öneriler için issue açın. **Güvenlik açıklarını issue
  olarak açmayın**, [SECURITY.md](SECURITY.md) yolunu izleyin.
- Pull request'ler küçük ve tek konulu olsun; neyi neden değiştirdiğinizi yazın.
- PrestaShop modülü **PHP 7.2.5 – 8.1** ile uyumlu kalmalı: PHP 8.0'a özgü
  sözdizimi (named arguments, `match`, nullsafe `?->`, union type vb.)
  kullanmayın. Göndermeden önce her dosyada `php -l` çalıştırın.
- Veritabanı erişiminde girdiyi `(int)` dönüşümü ya da `pSQL()` ile koruyun;
  şablonlarda her değişkeni `|escape:'html':'UTF-8'` ile basın.
- Kullanıcıya görünen metinler İngilizce kaynak olarak `$this->l()` ile yazılır;
  Türkçe karşılık `translations/tr.php` içindedir. Kaynak metin değişirse çeviri
  anahtarı da değişir.
- Gizli değer (anahtar, parola, gerçek müşteri verisi, gerçek telefon/e-posta)
  içeren commit kabul edilmez.
- Katkınız AFL-3.0 ([LICENSE](LICENSE)) ile lisanslanır. "inTusell" adı ve logosu
  lisans kapsamı dışındadır ([TRADEMARKS.md](TRADEMARKS.md)).

## English

- Open an issue for bugs and suggestions. **Never report security issues as
  public issues**; follow [SECURITY.md](SECURITY.md).
- Keep pull requests small and focused, and explain what changed and why.
- The PrestaShop module must stay compatible with **PHP 7.2.5 – 8.1** (no PHP
  8.0-only syntax such as named arguments, `match`, `?->`, union types); run
  `php -l` on every file before submitting.
- Guard database input with `(int)` casts or `pSQL()`; escape every template
  variable with `|escape:'html':'UTF-8'`.
- User-visible strings are written in English with `$this->l()`; the Turkish
  catalogue is `translations/tr.php`. Changing a source string changes its key.
- Commits containing secrets or real personal data (keys, passwords, real
  phone numbers or emails, customer data) are not accepted.
- Your contribution is licensed under AFL-3.0 ([LICENSE](LICENSE)). The
  "inTusell" name and logo are outside the licence ([TRADEMARKS.md](TRADEMARKS.md)).
