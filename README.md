# Opepen Market

Single-page market browser for Opepen Edition (`0x6339e5E072086621540D0362C4e3Cea0d643E114`, token IDs 1–16000). Consensus Met is a separate collection and is not listed here.

The page reads `data.json` for tokens, edition sizes, reveal state, sets, artists, and variants. It loads current listings from `listings.php` first, then sale history from `sales.json`. `listings.php` and `sales.php` keep the OpenSea API key in `config.php` or `OPENSEA_API_KEY`.

Sale history is a static file. The page does not rebuild it over HTTP. Create or replace `sales.json` with the CLI, then upload that file:

```bash
php sales.php --full   # first build, or a full rebuild
php sales.php          # incremental update when sales.json is already complete
```

After `sales.json` is on the server, **Download updated sales.json** fetches new sales, downloads the updated file, and writes it on the server when the directory is writable. The button stays hidden until you press Control-U (the Control key, not Command). Replace the server file with the download if you keep the upload copy yourself.

With no `sales.json`, the page still loads the collection and listings, and shows sale history as unavailable.

```bash
php -S 127.0.0.1:8080
```

Open `http://127.0.0.1:8080/`.
