# Opepen Market

Single-page market browser for Opepen Edition (`0x6339e5E072086621540D0362C4e3Cea0d643E114`, token IDs 1–16000). Consensus Met is a separate collection and is not listed here.

The page reads `data.json` for tokens, edition sizes, reveal state, sets, artists, and variants. `listings.php` and `sales.php` follow the DeepBlack OpenSea pattern and keep the API key in `config.php` or `OPENSEA_API_KEY`. With no key, the page still loads the collection and shows listings and sale history as unavailable.

```bash
php -S 127.0.0.1:8080
```

Open `http://127.0.0.1:8080/`.
