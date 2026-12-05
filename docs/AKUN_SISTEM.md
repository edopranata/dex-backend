# Akun sistem DEX Simulator

Satu catatan per akun sistem, dikelompokkan per jenis strategi: akun induk dan semua bayangannya berdampingan, dengan aturan singkat, patokan backtest, hasil live, dan pertanyaan untuk review. Satu file per aplikasi (keputusan pemilik, 2 Des 2026).

DEX punya dua macam akun sistem:

- **Akun auto-follow** (bagian 2): membeli setiap sinyal strategi analisa (sekarang v9) lewat mesin order yang sama dengan pemilik, dengan isian live, fee, gas, dan price impact.
- **Akun strategi** (bagian 3-8): strategi long FutureSim yang dijalankan di candle DEX sebagai posisi kertas, terpisah dari mesin order.

Sinyal bayangan (bagian 1) bukan akun. Isinya varian aturan sinyal yang diikuti di candle 15 menit untuk dibandingkan dengan sinyal asli.

Tempat lain, supaya satu fakta ada di satu tempat:

- Aturan sinyal v9 dan aturan pasar: [DOMAIN_RULES.md](DOMAIN_RULES.md).
- Cara kerja: [ARCHITECTURE.md](ARCHITECTURE.md), bagian Akun strategi dari FutureSim dan Seleksi akun.
- Alasan setiap versi, akun, dan perubahan: [DECISIONS.md](DECISIONS.md).
- Patokan backtest perpetual strategi yang dipindahkan dari FutureSim: `future/backend/docs/AKUN_SISTEM.md`.
- Aturan review 10 minggu lintas aplikasi (8 Feb 2027): `docs/EVALUASI_AKUN_SISTEM.md` repo bersama.
- Skrip dan bahan review: `dex/review/` repo bersama (tidak di git).

**Perbarui file ini** setiap kali akun ditambah, diubah, atau dimatikan (di commit yang sama), dan perbarui kolom live setiap audit mingguan (Minggu).

## Ringkasan per 2 Des 2026 11.30 WIB

- **24 akun sistem:**
  - 7 akun auto-follow;
  - 18 akun strategi: 1 utama (`three_layer_tp2r`), 9 bayangan (termasuk `martingale_atr10` sejak 5 Des), 7 eksperimen, dan pembanding `hold_btc`.

  Semuanya mulai dengan 10.000 USD. Seleksi akun menilai 23 (tanpa `hold_btc`). DEX tidak punya Akun saya terpisah: pemilik trading manual di akunnya sendiri, dan belum ada follow akun sistem.
- **Biaya:**
  - fee simulator 0,3% per swap;
  - price impact menurut likuiditas pool;
  - gas per swap: Solana, BNB Chain, dan Base $0,01; Ethereum $0,25.

  Akun auto-follow mengukur posisinya supaya rugi di stop, termasuk biaya beli dan jual, sama dengan 0,5% ekuitas. Maksimal 4 posisi, dan pembelian baru berhenti setelah rugi harian 3%.
- **Pasar:** BTC 17,7% di bawah SMA50 harian, tren 4 jam BTC turun, Fear & Greed 12. Akun strategi dengan filter BTC > SMA50 belum bisa trade. Di review akun itu dilaporkan sebagai "tidak teruji", bukan gagal.
- **Seleksi akun:**
  - tidak ada yang Aktif;
  - `martingale_long` tidak lolos karena profitnya negatif;
  - semua akun lain belum cukup data.

  Batas: 30 trade selesai, profit > 0% modal, R ≥ +0,1 untuk trade ber-stop, drawdown < 15%. Akun auto-follow dinilai dari lot versi strategi sekarang (v9). Akun strategi dinilai dari ekuitas sejak mulai.
- **Koreksi 2 Des 2026:** kas `martingale_long` kurang 305,10 USD karena bug pembukuan pada tambahan. Sudah diperbaiki dan kas dipulihkan (DECISIONS 2 Des). Drawdown akun ini sampai 2 Des terlalu besar sampai sekitar 3 poin.

Kolom live: trade selesai / terbuka / hasil (% modal, termasuk posisi terbuka) / drawdown terdalam. Drawdown akun auto-follow adalah drawdown ekuitas sejak akun dibuat, jadi mencakup versi lama.

## 1. Strategi sinyal v9 dan sinyal bayangannya

v9 live 30 Nov 2026 00.27 WIB, label `v9-fa8c88`. Strong Buy dengan skor di bawah 77 menjadi sinyal, kecuali token yang ikut BTC (korelasi ≥ 0,1) saat tren 4 jam BTC tidak naik. Buy dan Strong Buy menjadi Hold bila 10 holder teratas memegang ≥ 20% supply. Sinyal ditutup di analisa pertama yang tidak lagi Buy atau Strong Buy, atau di stop, TP, atau batas 72 jam.

Patokan: Strong Buy historis +0,07R per sinyal (PF 1,14). Sinyal-sinyal sebelumnya:
- v6: -16,44R dari 32 sinyal;
- v7: +0,09R per sinyal dari 31;
- v8: -0,19R per sinyal dari 30.

Bayangan filter BTC membaik di dua sampel: v7 +0,90R dan v8 +6,76R. Bahannya ada di `dex/review/hasil-v8-review-30nov.md` dan DECISIONS 30 Nov.

| Kelompok | Sejak | Isi | Sejak v9 live: masuk / selesai / total R bersih |
|---|---|---|---|
| sinyal v9 | 30 Nov | sinyal asli (harga isian live) | 17 / 16 / -0,87R (-0,05R per sinyal, menang 3); 2 kedaluwarsa tanpa entry |
| `btc_follower` | 30 Nov | Strong Buy yang ditahan filter BTC v9 | 26 / 23 / -2,35R |
| `v8_rule` | 30 Nov | aturan v8 (perlu analisa sebelumnya juga Buy) | 42 / 38 / -6,23R |
| `v7_rule` | 26 Nov | aturan v7 tanpa filter BTC (v9 + `btc_follower`) | 46 / 42 / -4,21R |
| `high_score` | 21 Nov | Strong Buy skor 77+ | 4 / 1 / -1,12R |
| `top10_holders` | 12 Nov | ditahan aturan holder 20% | 10 / 3 / -3,18R |
| `buy_watch` | 15 Nov | setiap Buy, dengan Fear & Greed | 16 / 5 / -3,96R |

R bayangan dihitung aplikasi di candle 15 menit tanpa biaya isian asli, jadi hanya dibandingkan antar-bayangan. Sinyal asli dibandingkan dengan exit yang sama lewat skrip review.

Kondisi 2 Des: 14 dari 19 sinyal v9 adalah BTW (BNB Chain), dengan masuk-keluar berulang dalam 1-3 jam. Sisanya SI (2), ARIA, GOOGLc, dan TAC.

Review:
- **v9 dinilai setelah sekitar 30 sinyal selesai.** Nilai v9 dibanding `v7_rule` adalah nilai filter BTC; dibanding `v8_rule` adalah nilai syarat konfirmasi.
- **Konsentrasi per token:** hasil tanpa BTW, dan sinyal pertama per token saja.
- **Saat BTC berbalik naik** (`docs/UJI_ULANG_PASAR_NAIK.md`): `buy_watch` menjawab usulan pemilik "Buy + Strong Buy saat BTC naik".

## 2. Akun auto-follow

Membeli setiap sinyal saat masuk zona entry, dengan stop dan tiga TP sinyal (sepertiga di 1,5R, 2,5R, 4R), stop ke harga masuk setelah TP1. Lot ikut ditutup saat sinyalnya selesai. Posisi semua akun juga dijual saat analisa token menjadi Sell, Strong Sell, atau Hindari (DECISIONS 12 Nov).

| Akun | Jenis | Mulai | Mengikuti | Patokan | Live v9 | Semua versi | Seleksi |
|---|---|---|---|---|---|---|---|
| `strong_buy` | induk | 31 Okt | Strong Buy | sinyal v9 di atas | 16 / 1 / -0,60% / 12,7%; -0,08R | 122 lot, -0,15R, menang 28,7% | belum cukup data |
| `all` | bayangan | 30 Okt | Buy dan Strong Buy | sama dengan `strong_buy` sejak v5 (12 Nov): Buy tidak lagi membuat sinyal | 16 / 1 / -0,63% / 9,15%; -0,08R | 135 lot, -0,16R | belum cukup data |
| `strong_buy_tp_near` | eksperimen | 30 Nov | Strong Buy, TP 1R / 1,5R / 2R dari harga isian | studi TP 96 Strong Buy: -0,06R lawan -0,10R dengan TP sinyal, masih negatif (`dex/review/hasil-30nov-tp.md`) | 13 / 1 / -0,26% / 0,59%; -0,03R | sama | belum cukup data |
| `bsc` | bayangan | 8 Nov | Buy dan Strong Buy di BNB Chain | tidak ada | 15 / 0 / -0,79% / 5,31%; -0,11R | 71 lot, -0,15R | belum cukup data |
| `solana` | bayangan | 8 Nov | Buy dan Strong Buy di Solana | tidak ada | 1 / 1 / +0,11% / 7,19%; +0,34R | 20 lot, -0,40R | belum cukup data |
| `ethereum` | bayangan | 8 Nov | Buy dan Strong Buy di Ethereum | tidak ada | 0 / 0 / 0% / 9,09% | 29 lot, -0,50R | belum cukup data |
| `buy` | bayangan | 31 Okt | hanya Buy | tidak ada | 0 / 0 / 0% / 14,17% | 26 lot, -0,52R; tidak ada lot sejak v5 | belum cukup data |

Catatan pengukuran (2 Des): tiga lot v6 di `all` dan `strong_buy` (VVV #191, Surplus #192, OWB #201) dan satu di `bsc` (EVAA #208) sempat tercatat terbuka, karena penjualan otomatis saat analisa Sell (16-18 Nov) tidak tertaut ke lotnya. Laporan diperbaiki 2 Des: penjualan itu dibagikan ke lot terbuka token yang sama (keluar "Dijual saat analisa Sell"), jadi angka semua versi kini memuatnya.

Review:
- **Pilihan jaringan** untuk dompet uang sungguhan: `bsc` lawan `solana` dan `ethereum`. Biaya gas Ethereum 25 kali jaringan lain.
- **`buy` dan `all`** tidak lagi berbeda dari `strong_buy` sejak v5, kecuali Buy menjadi sinyal lagi saat pasar naik. Calon dimatikan saat review besar bila tetap tanpa lot.
- **`strong_buy_tp_near` lawan `strong_buy`** di sinyal yang sama: apakah TP dekat menang setelah biaya.

## 3. Entry 3 lapis

Strategi akun strategi (bagian 3-8) diputuskan setiap jam di menit 8, 23, dan 38, dari candle DEX yang sudah tutup. Token yang masuk:
- semua token Market yang punya candle;
- likuiditas ≥ $50 ribu;
- satu posisi per koin, di pool paling likuid.

Ukuran posisi: rugi di stop 0,5% ekuitas termasuk biaya, maksimal 25% ekuitas dan 0,25% likuiditas pool. Tanpa stop: 10% ekuitas. Filter BTC memakai klines Bybit, sama dengan FutureSim. Short tidak ada, karena swap DEX tidak bisa short.

| Akun | Jenis | Mulai | Filter | TF | Patokan backtest | Live | Seleksi |
|---|---|---|---|---|---|---|---|
| `three_layer_tp2r` | **utama** | 28 Nov | BTC > SMA50 harian | H1 (H4) | belum diuji di DEX; perpetual: FutureSim bagian 1 | 0 / 0 / 0% / 0% | belum cukup data |
| `three_layer_any` | bayangan | 28 Nov | tanpa | H1 (H4) | belum diuji di DEX | 0 / 0 / 0% / 0% | belum cukup data |

Review: belum pernah masuk sama sekali, termasuk `three_layer_any` yang tanpa filter BTC. Divergence RSI 4 jam, konfirmasi 1 jam, volume 1,5×, dan EMA50/200 jarang terpenuhi bersamaan di token DEX yang riwayatnya pendek. Saat review dicek berapa token yang punya cukup candle untuk EMA200 4 jam.

## 4. Tren harian (long saja)

Memegang koinnya selama sinyal menyala, dan USD selama sinyal mati. Koinnya cbBTC dan WETH di DEX.

| Akun | Jenis | Mulai | Sinyal | Patokan backtest | Live | Seleksi |
|---|---|---|---|---|---|---|
| `btc_trend` | bayangan | 28 Nov | cbBTC selama BTC > SMA50 | belum diuji di DEX; perpetual (dua arah): FutureSim bagian 2; spot long saja: SpotSim `btc_sma50` | 0 / 0 / 0% / 0% | belum cukup data |
| `eth_btc_trend` | bayangan | 28 Nov | WETH selama BTC > SMA50 | idem | 0 / 0 / 0% / 0% | belum cukup data |
| `eth_trend` | bayangan | 28 Nov | WETH selama ETH > SMA50 | idem | 0 / 0 / 0% / 0% | belum cukup data |

Review: dibandingkan dengan akun yang sama di SpotSim (`btc_sma50`, `eth_btc_sma50`, `eth_sma50`) dan FutureSim, sehingga beda biaya swap dan isian DEX terhadap spot terlihat. Ini pertanyaan 6 review.

## 5. Momentum 4 jam BUY

Entry di close 4 jam, stop 2× ATR14, BTC > SMA50 harian (kecuali `engulfing_4h`: BTC > EMA200 4 jam). Aturan dan patokan perpetual sama dengan FutureSim bagian 3. Belum ada backtest di DEX.

| Akun | Jenis | Mulai | Aturan | Live | Seleksi |
|---|---|---|---|---|---|
| `willy_momentum_long` | eksperimen | 28 Nov | Willy naik melewati -50; keluar close di bawah EMA50 | 0 / 0 / 0% / 0% | belum cukup data |
| `willy_half_be` | bayangan | 28 Nov | Willy, separuh di 0,5R lalu stop ke harga masuk | 0 / 0 / 0% / 0% | belum cukup data |
| `willy_be_1r` | bayangan | 28 Nov | Willy, stop ke harga masuk di 1R | 0 / 0 / 0% / 0% | belum cukup data |
| `willy_h4` | bayangan | 28 Nov | Willy + close 4 jam di atas SMA50 4 jam | 0 / 0 / 0% / 0% | belum cukup data |
| `ttm_squeeze_long` | eksperimen | 28 Nov | TTM squeeze + volume 2× | 0 / 0 / 0% / 0% | belum cukup data |
| `ichimoku_4h` | eksperimen | 28 Nov | close menembus awan, tenkan > kijun | 0 / 0 / 0% / 0% | belum cukup data |
| `engulfing_4h` | eksperimen | 28 Nov | engulfing bullish 4 jam, BTC > EMA200 4 jam | 0 / 0 / 0% / 0% | belum cukup data |

Kondisi 2 Des: minggu ini filter BTC menahan Ichimoku 5 setup, setiap akun Willy 4, dan Engulfing 1. Rencana setup itu disimpan di `blocked_setups` untuk review.

Review: selisih DEX lawan FutureSim dan SpotSim untuk sinyal yang sama adalah beban biaya. Biaya DEX dihitung per trade: fee 0,3% dua kali, ditambah price impact dan gas.

## 6. Swing Fibonacci 4 jam

| Akun | Jenis | Mulai | Aturan | Patokan backtest DEX | Live | Seleksi |
|---|---|---|---|---|---|---|
| `swing_fib_4h` | eksperimen | 28 Nov | aturan FutureSim, long saja, BTC > SMA50, limit di 0,236 | uji 20 Nov: 30 trade dari 140 token (riwayat 4 jam median 55 hari), -0,10R setelah biaya DEX; terlalu sedikit (`dex/review/hasil-20nov-swing-fib.md`) | 0 / 0 / 0% / 0% | belum cukup data |

Review: uji ulang backtest sekitar Feb 2027, saat riwayat 4 jam ≥ 6 bulan untuk ≥ 100 token (STATUS → Menunggu).

## 7. Supertrend harian BUY

Supertrend (10, 3) berbalik naik di close harian. Stop di garis Supertrend, dinilai hanya di close harian. Tanpa varian EMA200, karena hanya 48 token punya 200 candle harian.

| Akun | Jenis | Mulai | Filter | Patokan backtest DEX | Live | Seleksi |
|---|---|---|---|---|---|---|
| `supertrend_1d` | eksperimen | 29 Nov | tanpa | uji cepat Agu 2025 - Nov 2026: 127 trade +1,52R, tanpa 5 terbaik +0,91R; entry acak tanpa 5 terbaik +0,21R; ada bias token bertahan (DECISIONS 29 Nov) | 0 / 2 / -0,49% / 0,56% | belum cukup data |
| `supertrend_1d_btc` | bayangan | 29 Nov | BTC > SMA50 | sama | 0 / 0 / 0% / 0% | belum cukup data |

Kondisi 2 Des: `supertrend_1d` memegang WOJAK (Solana) sejak 30 Nov dan EUL (Ethereum) sejak 1 Des.

Review: patokan dari token yang masih likuid sekarang, jadi kemungkinan terlalu bagus. Dinilai bersama akun yang sama di FutureSim dan SpotSim.

## 8. Martingale long

Sepuluh token Market paling likuid, tanpa Ethereum sejak 28 Nov karena gas $0,25 lebih besar dari target ronde (DECISIONS 28 Nov). Aturan ronde:
- order pertama di pasar;
- tambah tiap 2% di bawah order pertama, ukuran ×1,5, sampai 8 kali;
- TP 1,5% di atas harga rata-rata;
- tanpa stop.

Tangga penuh memakai seluruh modal, dan order pertama sekitar $13.

| Akun | Jenis | Mulai | Patokan backtest | Live | Seleksi |
|---|---|---|---|---|---|
| `martingale_long` | eksperimen | 28 Nov | belum diuji di DEX; perpetual: FutureSim bagian 7 (+10,5% per tahun, drawdown -35,8%) | 116 / 10 / -3,18% / 6,14% (drawdown sebelum perbaikan 2 Des terlalu besar); 113 menang, 3 kalah; biaya 0,50% modal | tidak lolos (profit negatif) |

Kondisi 2 Des: ronde selesai bersih +32 USD (115 kena target, rata-rata +0,78% per ronde). Hasil negatif berasal dari satu ronde: ARIA (BNB Chain) sejak 30 Nov sudah memakai tangga penuh (8 tambahan, biaya 983 USD) dengan rata-rata 0,3166, sedangkan harganya 0,2050 (-35%), sekitar -348 USD. Kesembilan ronde lain kecil (order pertama sampai tambahan pertama).

Daftar token ikut berubah menurut likuiditas, dan sekarang memuat saham tertokenisasi di Base (NVDAc, GOOGLc, SPCXc).

### `martingale_atr10` (bayangan, mulai 5 Des)

Ronde sama dengan `martingale_long`, dengan dua perbedaan:
- hanya masuk ke token dengan ATR harian (14 hari yang sudah selesai) ≤ 10% harga;
- ronde dijual 25% di bawah harga pertama.

Dalam candle yang menembus stop, tambahan di atas stop terisi lebih dulu. Ukuran ronde tetap seperti `martingale_long`, dan R tidak dihitung karena stop membatasi seluruh ronde.

Patokan dari replay 24 Okt – 5 Des (pasar turun seluruhnya, 15 tanggal mulai, `dex/review/martingale/hasil-05dec.md`):

| Akun | Hasil median | Untung di | DD terburuk |
|---|---|---|---|
| `martingale_atr10` | −0,7% | 0/15 | −3,5% |
| `martingale_long` | −10,5% | 0/15 | −16,1% |

Batas ATR 10% dipilih setelah melihat data, jadi akun ini menguji apakah filter itu mengecilkan rugi. Akun ini bukan strategi yang terbukti untung.

Uji ulang 5 Des: replay ronde live cocok 264/267. Setiap varian `martingale_long` rugi di 15 tanggal mulai: batas waktu dan stop setelah 8/8 memperburuk, likuiditas ≥ 1 juta tidak menolong. Per koin sejak 2022 (Bybit), setiap koin akhirnya macet di satu ronde penuh, dan riwayat pulih yang bagus tidak melindungi: EVAA kembali 5 kali, lalu ronde keenam jatuh −94%.

Review:
- **Ronde tanpa stop di token DEX** bisa turun jauh lebih dalam dari kontrak besar di FutureSim. Dicatat: ronde dengan tangga penuh, kedalaman terburuk, dan berapa ronde kecil yang dibutuhkan untuk menutup satu ronde seperti ARIA.
- **Dibandingkan dengan `martingale_long` FutureSim:** aturan sama, tetapi kontrak dan biaya berbeda.

## 9. Pembanding

| Akun | Jenis | Mulai | Isi | Live |
|---|---|---|---|---|
| `hold_btc` | pembanding | 28 Nov | cbBTC (Base) dibeli sekali di 59.284,84 dan tidak dijual | +0,81% |

Di luar akun sistem: trade kertas Token Baru (pembanding, A, B, C) dicatat di menu Token Baru dan direview sekitar 15-20 Des 2026 (STATUS).
