<?php

use App\Services\Strategies\Rules\EngulfingFourHour;
use App\Services\Strategies\Rules\EthBtcTrendLong;
use App\Services\Strategies\Rules\EthTrendLong;
use App\Services\Strategies\Rules\HoldBtc;
use App\Services\Strategies\Rules\IchimokuLong;
use App\Services\Strategies\Rules\MartingaleAtr;
use App\Services\Strategies\Rules\MartingaleLong;
use App\Services\Strategies\Rules\SupertrendDaily;
use App\Services\Strategies\Rules\SupertrendDailyBtc;
use App\Services\Strategies\Rules\SwingFibonacciLong;
use App\Services\Strategies\Rules\ThreeLayerAnyMarket;
use App\Services\Strategies\Rules\ThreeLayerTp2r;
use App\Services\Strategies\Rules\TrendLong;
use App\Services\Strategies\Rules\TtmSqueezeLong;
use App\Services\Strategies\Rules\WillyMomentumBreakeven;
use App\Services\Strategies\Rules\WillyMomentumH4;
use App\Services\Strategies\Rules\WillyMomentumHalfBreakeven;
use App\Services\Strategies\Rules\WillyMomentumLong;

// Opsi per model untuk kedua slot Groq. GPT-OSS berpikir dulu dan token itu ikut dihitung; "low" cukup untuk
// sentimen & ringkasan. Qwen di Groq bisa tanpa berpikir sama sekali (uji 11 Nov: 0 token berpikir, <1 detik).
$groqRequestByModel = [
    'openai/gpt-oss' => ['reasoning_effort' => 'low', 'include_reasoning' => false],
    'qwen/' => ['reasoning_effort' => 'none'],
];

return [

    // Vue app built by `npm run build:laravel` (served for every non-API path).
    'spa_index' => public_path('index.html'),

    /*
    |--------------------------------------------------------------------------
    | Simulator
    |--------------------------------------------------------------------------
    |
    | Uang virtual. Fee meniru fee swap DEX (Uniswap/Raydium ~0.25-0.3%).
    | Slippage dihitung dari likuiditas pool (model constant product).
    |
    */

    'simulator' => [
        'starting_balance' => (float) env('SIM_STARTING_BALANCE', 10000),
        'fee_rate' => (float) env('SIM_FEE_RATE', 0.003),
        'max_tokens' => (int) env('SIM_MAX_TOKENS', 20),
        // Keputusan pemilik 12 Nov 2026: posisi semua akun (termasuk auto-follow) dijual di harga pasar begitu analisa
        // token itu menjadi salah satu rekomendasi ini, dan order yang masih menunggu dibatalkan. Hasil sinyal tidak
        // berubah. Data 12 Nov: 13 dari 165 sinyal selesai sempat Sell/Strong Sell/Avoid setelah entry; keluar saat itu
        // -2,76R dibanding -7,32R sebenarnya (9 lebih baik, 3 lebih buruk), hampir semuanya Buy sebelum v4.
        'close_on_sell' => (bool) env('SIM_CLOSE_ON_SELL', true),
        'close_on_recommendations' => ['SELL', 'STRONG_SELL', 'AVOID'],
        'min_order_usd' => 1,
        // Harga lebih tua dari ini dianggap basi dan diambil ulang sebelum order dieksekusi.
        'max_price_age_seconds' => 30,
        // Dua pengecekan harga berurutan harus setuju sebelum order terisi; jeda lebih lama berarti menunggu lagi.
        // Sejak 20 Nov 2026 pengecekan kedua harus berasal dari snapshot DEX Screener yang berbeda (data tiap pair
        // diperbarui sekitar tiap 30 detik, jadi tarikan 15 detik sering membaca snapshot yang sama).
        'confirmation_max_gap_seconds' => 120,
        // Saat harga DEX Screener membuat order atau sinyal terisi, harganya dicek ke pool yang sama di
        // GeckoTerminal (sumber grafik). Beda lebih dari tolerance_pct: yang dipakai harga GeckoTerminal.
        // Audit 10 Nov 2026: 4 dari 149 isi jauh di luar candle (STANK -12%, FLOAT +8-10%); feed hanya 4
        // digit sehingga 139 isi wajar juga memakai harga yang sama dua kali, jadi itu tidak bisa dipakai.
        // Audit 26 Nov 2026: TAC dijual 4,9% di bawah candle karena masih di dalam 5%; dari 442 isian yang dicek
        // sejak 1 Nov, 32 berselisih 3-5% dan di semuanya harga GeckoTerminal paling jauh 1% dari candle 15 menit.
        'cross_check' => [
            'enabled' => (bool) env('PRICE_CROSS_CHECK', true),
            'tolerance_pct' => 3.0,
            // Harga pembanding dipakai ulang selama ini, supaya satu token tidak menghabiskan jatah GeckoTerminal.
            'cache_seconds' => 45,
            // Paling lama menunggu giliran request; lewat dari ini order ditahan sampai pengecekan berikutnya.
            'max_wait_seconds' => 8,
            // Pool yang quote-nya bukan token utama (TAC/SPX 25-26 Nov, STANK/STONK 9 Nov): DEX Screener dan
            // GeckoTerminal menilai quote itu berbeda 3-5% ke dua arah, jadi harga GeckoTerminal (sumber candle) selalu
            // dipakai. Bila GeckoTerminal tidak bisa ditanya, isian menunggu paling lama sekian menit, baru memakai DEX
            // Screener (seperti jual saat analisa Sell).
            'major_quotes' => ['SOL', 'WSOL', 'WETH', 'ETH', 'WBNB', 'BNB', 'USDC', 'USDT', 'USDS', 'DAI', 'USDBC', 'USDE', 'FDUSD', 'WBTC', 'CBBTC', 'BTCB'],
            'minor_quote_max_wait_minutes' => 14,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Jaringan
    |--------------------------------------------------------------------------
    |
    | Key = chainId versi DEX Screener. Nilai = id jaringan di GeckoTerminal
    | dan GoPlus. GoPlus untuk Solana memakai endpoint terpisah.
    |
    */

    // short: kode jaringan di URL halaman token, misalnya /tokens/JOB-SOL.
    'chains' => [
        'solana' => ['label' => 'Solana', 'short' => 'SOL', 'geckoterminal' => 'solana', 'goplus' => 'solana'],
        'ethereum' => ['label' => 'Ethereum', 'short' => 'ETH', 'geckoterminal' => 'eth', 'goplus' => '1'],
        'base' => ['label' => 'Base', 'short' => 'BASE', 'geckoterminal' => 'base', 'goplus' => '8453'],
        'bsc' => ['label' => 'BNB Chain', 'short' => 'BSC', 'geckoterminal' => 'bsc', 'goplus' => '56'],
        'arbitrum' => ['label' => 'Arbitrum', 'short' => 'ARB', 'geckoterminal' => 'arbitrum', 'goplus' => '42161'],
        'polygon' => ['label' => 'Polygon', 'short' => 'POL', 'geckoterminal' => 'polygon_pos', 'goplus' => '137'],
        'optimism' => ['label' => 'Optimism', 'short' => 'OP', 'geckoterminal' => 'optimism', 'goplus' => '10'],
        'avalanche' => ['label' => 'Avalanche', 'short' => 'AVAX', 'geckoterminal' => 'avax', 'goplus' => '43114'],
    ],

    // Jupiter Tokens API v2. Tanpa key sekitar 30 request per menit (dicek 11 Nov 2026); key diisi pemilik bila perlu.
    'jupiter' => [
        'base_url' => env('JUPITER_BASE_URL', 'https://api.jup.ag'),
        'key' => env('JUPITER_API_KEY'),
    ],

    // Birdeye Data Services, key milik pemilik. Paket Standard gratis: 30.000 unit per bulan, 1 request per detik
    // (dicek 12 Nov 2026). Syarat layanannya melarang membagikan atau menampilkan datanya ke pihak lain.
    'birdeye' => [
        'base_url' => env('BIRDEYE_BASE_URL', 'https://public-api.birdeye.so'),
        'key' => env('BIRDEYE_API_KEY'),
    ],

    // Fase R (Radar Whale), hanya pencatatan: daftar trader paling untung disimpan sekali sehari untuk mengukur
    // apakah wallet bertahan di daftar itu. Tanpa key Birdeye tidak ada yang diambil. Satu daftar = 1 request
    // = 30 unit; 2 jaringan x 3 daftar = 180 unit per hari, sekitar 5.400 dari 30.000 unit per bulan.
    'radar' => [
        'enabled' => (bool) env('RADAR_TRADER_RANKINGS', true),
        'chains' => ['solana', 'bsc'],
        // Diurutkan menurut untung terealisasi atau skor trader, bukan total PnL: untung yang belum dijual bisa
        // mencapai puluhan juta dolar di atas kertas dan mengisi daftar dengan pemegang lama.
        'lists' => [
            ['period' => 'yesterday', 'sort_by' => 'realized_pnl'],
            ['period' => '1W', 'sort_by' => 'realized_pnl'],
            ['period' => '30d', 'sort_by' => 'trader_score'],
        ],
        'limit' => 100,
        // Di bawah 1.000 request (30.000 unit) per bulan, dengan ruang untuk percobaan manual.
        'monthly_request_budget' => 600,
        'retention_days' => 180,
    ],

    // API publik GeckoTerminal dibatasi per IP; naikkan jika memakai paket berbayar.
    'geckoterminal_requests_per_minute' => (int) env('GECKOTERMINAL_RPM', 10),

    // Candle: hanya 15m yang diambil rutin; 1h, 4h, dan 1d dirakit dari 15m. Uji 7 Nov pada 5.164 analisa:
    // skor teknikal sama persis dengan candle GeckoTerminal, jadi versi strategi tidak berubah.
    // Cek keamanan dan holder lewat GoPlus. Jeda antar-token supaya tidak ditolak (20 sekaligus: 3 terakhir ditolak).
    'security' => [
        'spacing_seconds' => (int) env('SECURITY_SPACING_SECONDS', 10),
    ],

    'candles' => [
        // Tiap siklus: 96 candle terakhir (24 jam), supaya koreksi data GeckoTerminal ikut terbawa. Jumlah
        // candle tidak menambah permintaan; yang dihitung batas GeckoTerminal adalah permintaannya.
        'sync_limit' => 96,
        // Token baru atau kembali ke Market: 15m paling jauh 7 hari (672 candle, di bawah batas 1.000).
        'backfill_days' => 7,
        // Bila celah lebih panjang dari itu, 1h, 4h, dan 1d diambil langsung sekali.
        'history_limit' => 300,
        'built' => ['1h', '4h', '1d'],
        // 15m menjadi sumber, jadi disimpan lebih lama dari timeframe lain yang dulu diambil sendiri.
        'keep_15m_days' => 90,
        // Token yang sudah keluar Market tetap diambil 15m-nya, bergiliran: sekian token per jam, yang candle-nya
        // paling lama duluan. Tanpa batas jumlah token; data tetap utuh selama giliran tiap token di bawah
        // backfill_days.
        'out_of_market_per_hour' => (int) env('CANDLES_OUT_OF_MARKET_PER_HOUR', 10),
        // Giliran di atas dibagi ke sekian putaran per jam (jadwal market:candles --out-of-market).
        'out_of_market_runs_per_hour' => 4,
        // Token di luar Market yang punya sinyal atau sinyal bayangan dalam sekian hari terakhir mendapat giliran
        // sendiri: diambil lagi bila 15m-nya lebih lama dari recent_refresh_hours, paling banyak recent_per_hour
        // token per jam, supaya catatan bayangan (trailing ATR, exit setelah sinyal) tidak tertinggal ±9 jam.
        'recent_signal_days' => 14,
        'recent_refresh_hours' => 2,
        'recent_per_hour' => 40,
    ],

    /*
    |--------------------------------------------------------------------------
    | Acuan pasar
    |--------------------------------------------------------------------------
    |
    | Aset utama yang diikuti sebagai pembanding, bukan untuk ditradingkan: tidak masuk Market, tetapi candle-nya
    | ikut diambil setiap putaran market:candles. Tanpa alamat, token dicari dari jaringan dan simbol (yang
    | likuiditasnya terbesar). Dengan alamat, token dibuat bila belum ada. BTC memakai pool cbBTC/USDC di Base
    | (harga DEX, tidak dicampur harga bursa terpusat); pool dibuat 22 Okt 2026, ganti di sini bila pindah.
    |
    */

    'benchmarks' => [
        'BTC' => [
            'chain' => 'base',
            'symbol' => 'cbBTC',
            'name' => 'Coinbase Wrapped BTC',
            'token_address' => '0xcbb7c0000ab88b473b1f5afd9ef808440eed33bf',
            'pair_address' => '0x42609aa1e58c5dd7e5a012dc74118fff975f0eac',
            'quote_symbol' => 'USDC',
            'dex_id' => 'aerodrome-slipstream',
        ],
        'SOL' => ['chain' => 'solana', 'symbol' => 'SOL'],
        'ETH' => ['chain' => 'ethereum', 'symbol' => 'WETH'],
    ],

    // Jobs that call GeckoTerminal run on their own queue (worker "queue-market"), so analysis
    // and Telegram notifications on the default queue never wait behind the API rate limit.
    'market_data_queue' => 'market-data',

    // Pair dengan likuiditas di bawah ini disembunyikan dari hasil pencarian (banyak token spam).
    'min_search_liquidity_usd' => 20000,

    /*
    |--------------------------------------------------------------------------
    | Whale tracker
    |--------------------------------------------------------------------------
    |
    | Ambang whale per token = clamp(likuiditas * ratio, floor, min_usd).
    | $10.000 di pool $50.000 itu sangat besar, jadi ambang menyesuaikan pool.
    |
    */

    'whale' => [
        'min_usd' => (float) env('WHALE_MIN_USD', 10000),
        'floor_usd' => (float) env('WHALE_FLOOR_USD', 1000),
        'liquidity_ratio' => 0.02,
        'lookback_hours' => 24,
        // Transaksi whale disimpan sekian hari (sejak 15 Nov 2026; sebelumnya 60), supaya riwayat wallet mencakup
        // beberapa fase pasar. Sekitar 300 ribu baris per tahun.
        'keep_days' => (int) env('WHALE_KEEP_DAYS', 180),
    ],

    /*
    |--------------------------------------------------------------------------
    | Discovery: token ditemukan otomatis, bukan diinput user
    |--------------------------------------------------------------------------
    |
    | Sumber kandidat: GeckoTerminal trending pools (per jaringan), CoinGecko
    | trending search, dan DEX Screener boosts (iklan berbayar, bobot kecil).
    | Kandidat yang lolos filter dicek mendalam (GoPlus + transaksi whale),
    | lalu yang terbaik otomatis dipantau dan dianalisis seperti token lain.
    |
    */

    // CoinMarketCap (pemilik, 29 Nov 2026): metrik global tiap jam untuk kondisi pasar saat entry. Paket Basic gratis,
    // 15.000 kredit per bulan, 1 kredit per panggilan; WebSocket baru ada di paket Startup. Key diisi pemilik di Admin.
    'cmc' => [
        'api_key' => env('CMC_API_KEY'),
        'base_url' => env('CMC_BASE_URL', 'https://pro-api.coinmarketcap.com'),
    ],

    'discovery' => [
        'networks' => ['solana', 'base', 'ethereum', 'bsc'],
        'trending_duration' => '6h',
        'use_coingecko_trending' => true,
        'use_dexscreener_boosts' => true,
        // Daftar Jupiter (Solana) hanya dicatat sejak 12 Nov: tidak mengubah skor, cek mendalam, atau token yang masuk
        // Market. Dua request per putaran (top trending dan top organic score).
        'use_jupiter' => (bool) env('DISCOVERY_USE_JUPITER', true),
        'jupiter_interval' => '6h',
        'jupiter_limit' => 30,
        // Catatan sumber per putaran discovery, untuk mengukur apakah kecocokan antar-sumber memilih token lebih baik.
        'sighting_retention_days' => 60,
        'coingecko_key' => env('COINGECKO_DEMO_API_KEY'),
        'min_liquidity_usd' => 50_000,
        'min_volume_h24_usd' => 100_000,
        'min_age_hours' => 24,
        // Kandidat yang dicek mendalam per putaran (tiap cek whale = 1 request GeckoTerminal).
        'deep_check_limit' => 8,
        'security_recheck_hours' => 6,
        'whale_recheck_minutes' => 60,
        'min_security_score' => 50,
        'weights' => [
            'trend' => 0.30,
            'attention' => 0.15,
            'whale' => 0.35,
            'security' => 0.20,
        ],
        'auto_track' => (bool) env('DISCOVERY_AUTO_TRACK', true),
        'auto_track_min_score' => 65,
        // Token baru maksimal per putaran discovery, supaya Market tidak berganti terlalu cepat.
        'max_new_per_run' => 3,
        // Pair yang dihargai dalam token lain (STANK/STONK, Dacity/TTWO) membawa gerak token itu ke harga USD.
        // Bila token yang sama punya pair dengan quote ini dan likuiditas cukup, pair itu yang dipakai.
        'standard_quotes' => ['SOL', 'WSOL', 'WETH', 'ETH', 'WBNB', 'BNB', 'USDC', 'USDT', 'USD1', 'DAI', 'USDBC'],
        'excluded_symbols' => [
            'USDC', 'USDT', 'DAI', 'USDE', 'FDUSD', 'PYUSD', 'USD1', 'USDS', 'TUSD', 'USDG', 'EURC',
            'WETH', 'ETH', 'WBTC', 'CBBTC', 'BTC', 'SOL', 'WSOL', 'WBNB', 'BNB', 'STETH', 'WSTETH', 'JITOSOL', 'MSOL',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Watchlist otomatis (daftar Market)
    |--------------------------------------------------------------------------
    |
    | Token yang tidak dikunci (pin) dan tidak dipakai (posisi, order pending,
    | sinyal terbuka) dikeluarkan jika skornya menurun selama seminggu. Saat
    | Market penuh (SIM_MAX_TOKENS), kandidat discovery yang kuat menggantikan
    | token terlemah. Token yang ditambahkan manual otomatis dikunci.
    |
    */

    'watchlist' => [
        'decline_window_days' => 7,
        // Butuh minimal sekian hari data skor sebelum menilai tren.
        'min_history_days' => 3,
        // Total penurunan rata-rata skor harian (awal vs akhir periode).
        'min_decline_points' => 8,
        // Porsi hari yang skornya turun dibanding hari sebelumnya.
        'min_down_day_ratio' => 0.6,
        // Token dengan skor terkini di atas ini tidak dikeluarkan walau sedang turun.
        'keep_if_score_at_least' => 60,
        // Saat Market penuh, hanya token dengan skor di bawah ini yang boleh digantikan.
        'replace_below_score' => 50,
        // Token yang baru masuk tidak boleh digantikan selama ini, supaya sempat dianalisis.
        'replace_grace_hours' => 24,
        // Token yang baru dikeluarkan tidak dimasukkan lagi selama ini.
        're_add_cooldown_days' => 3,
    ],

    /*
    |--------------------------------------------------------------------------
    | Backup database
    |--------------------------------------------------------------------------
    |
    | Backup terjadwal dibuat cron di host (deploy/backup.sh, memakai container
    | MySQL). Folder backup host di-mount ke sini sehingga admin bisa melihat,
    | mengunduh, dan membuat backup manual (dengan jeda) dari aplikasi.
    |
    */

    'backup' => [
        'path' => env('BACKUP_PATH', storage_path('app/backups')),
        'manual_cooldown_minutes' => (int) env('BACKUP_COOLDOWN_MINUTES', 60),
        // Zona waktu nama file (sama dengan cron di host).
        'timezone' => env('BACKUP_TIMEZONE', 'Asia/Jakarta'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Berita (RSS gratis; CryptoPanic sudah tidak punya paket gratis)
    |--------------------------------------------------------------------------
    */

    'news' => [
        'feeds' => [
            'CoinDesk' => 'https://www.coindesk.com/arc/outboundfeeds/rss/',
            'Cointelegraph' => 'https://cointelegraph.com/rss',
            'Decrypt' => 'https://decrypt.co/feed',
            'The Block' => 'https://www.theblock.co/rss.xml',
        ],
        'lookback_hours' => 48,
        'sentiment_batch_size' => 20,
    ],

    /*
    |--------------------------------------------------------------------------
    | AI (opsional). Tanpa API key, sentimen memakai kamus kata sederhana.
    |--------------------------------------------------------------------------
    */

    'ai' => [
        // Provider utama dipakai dulu; cadangan dipakai saat utama dijeda (limit, kuota, error) atau anggarannya habis.
        'provider' => env('AI_PROVIDER', 'none'),
        'fallback_provider' => env('AI_FALLBACK_PROVIDER', 'none'),
        // Cadangan kedua: dipakai bila utama dan cadangan pertama sama-sama dijeda atau anggarannya habis.
        'fallback_provider_2' => env('AI_FALLBACK_PROVIDER_2', 'none'),
        // Cadangan ketiga: dipakai bila tiga provider sebelumnya dijeda atau anggarannya habis.
        'fallback_provider_3' => env('AI_FALLBACK_PROVIDER_3', 'none'),
        // Bagian anggaran harian tiap provider yang hanya boleh dipakai sentimen berita, karena sentimen ikut
        // menentukan skor. Ringkasan berhenti memakai provider itu begitu sisanya tinggal bagian ini
        // (11 Nov: ketiga provider habis pukul 16.41 WIB oleh ringkasan, sentimen jatuh ke kamus kata).
        'sentiment_reserve_percent' => (int) env('AI_SENTIMENT_RESERVE_PERCENT', 20),
        'gemini' => [
            'key' => env('GEMINI_API_KEY'),
            // Alias "latest" mengikuti versi terbaru, jadi tidak pensiun seperti model bernomor.
            'model' => env('GEMINI_MODEL', 'gemini-flash-lite-latest'),
            // Anggaran agar tidak melewati free tier; request di atasnya pindah ke cadangan atau template/kamus.
            // AI Studio 11 Nov, Gemini 3.5 Flash Lite gratis: 15 request/menit, 500/hari; sisanya ruang aman.
            'max_per_minute' => (int) env('GEMINI_MAX_PER_MINUTE', env('AI_MAX_REQUESTS_PER_MINUTE', 12)),
            'max_per_day' => (int) env('GEMINI_MAX_PER_DAY', env('AI_MAX_REQUESTS_PER_DAY', 450)),
            // Kuota harian Google dihitung ulang tengah malam waktu Pasifik (15.00 WIB, 16.00 WIB saat musim panas AS).
            'daily_reset_timezone' => 'America/Los_Angeles',
        ],
        // Slot Gemini kedua dengan key yang sama: kuota gratis Google dihitung per model, jadi model lain punya
        // kuota sendiri. AI Studio 11 Nov: Gemma 4 26B/31B 30 request/menit, 16K token/menit, 14.400/hari.
        // Uji 11 Nov: 31B menjawab 503 (permintaan tinggi), 26B menjawab dalam 1,5 detik dengan thinking minimal.
        'gemini_2' => [
            'key_from' => 'gemini',
            'model' => env('GEMINI_2_MODEL', 'gemma-4-26b-a4b-it'),
            // 16K token/menit dibagi ±1.800 token per request.
            'max_per_minute' => (int) env('GEMINI_2_MAX_PER_MINUTE', 6),
            'max_per_day' => (int) env('GEMINI_2_MAX_PER_DAY', 1000),
            'daily_reset_timezone' => 'America/Los_Angeles',
            // Tanpa ini Gemma 4 berpikir ±500 token dan 13 detik dulu; thinkingBudget tidak didukung Gemma.
            'request_by_model' => [
                'gemma-4' => ['thinkingConfig' => ['thinkingLevel' => 'minimal']],
            ],
        ],
        // Groq juga menghitung kuota gratis per model (11 Nov: 30 request/menit, 1.000/hari, 8K token/menit,
        // 200K token/hari untuk gpt-oss-120b, gpt-oss-20b, dan qwen3.8-27b). Yang lebih dulu habis adalah token.
        // Uji 11 Nov dengan prompt produksi: sentimen 20 berita ±1.550-1.650 token, ringkasan ±650-750 token.
        'groq' => [
            'key' => env('GROQ_API_KEY'),
            'base_url' => 'https://api.groq.com/openai/v1',
            // Model produksi dengan batas publik; Llama di Groq kini tertulis "contact sales".
            // Uji 11 Nov: 120B lebih dekat ke skor Gemini dan ringkasannya lebih hati-hati daripada 20B.
            'model' => env('GROQ_MODEL', 'openai/gpt-oss-120b'),
            // 8K token/menit muat ±4 request sentimen.
            'max_per_minute' => (int) env('GROQ_MAX_PER_MINUTE', 4),
            // 200K token/hari dibagi ±1.650 token (kasus terburuk: semuanya sentimen).
            'max_per_day' => (int) env('GROQ_MAX_PER_DAY', 120),
            'request_by_model' => $groqRequestByModel,
        ],
        // Slot Groq kedua dengan key yang sama dan kuota model ini sendiri.
        'groq_2' => [
            'key_from' => 'groq',
            'base_url' => 'https://api.groq.com/openai/v1',
            'model' => env('GROQ_2_MODEL', 'openai/gpt-oss-20b'),
            'max_per_minute' => (int) env('GROQ_2_MAX_PER_MINUTE', 4),
            'max_per_day' => (int) env('GROQ_2_MAX_PER_DAY', 120),
            'request_by_model' => $groqRequestByModel,
        ],
        'openrouter' => [
            'key' => env('OPENROUTER_API_KEY'),
            'base_url' => 'https://openrouter.ai/api/v1',
            // "openrouter/free" memilih model gratis yang sedang tersedia dan mendukung JSON. Gemma gratis dilayani
            // Google AI Studio, yang ikut sibuk saat Gemini sibuk (HTTP 429 pada uji 8 Nov), jadi tidak dipakai.
            'model' => env('OPENROUTER_MODEL', 'openrouter/free'),
            // Akun tanpa pembelian kredit: 20 request/menit dan 50/hari untuk semua model gratis.
            'max_per_minute' => (int) env('OPENROUTER_MAX_PER_MINUTE', 10),
            'max_per_day' => (int) env('OPENROUTER_MAX_PER_DAY', 45),
            // Batas harian model gratis dihitung ulang pukul 00.00 UTC.
            'daily_reset_timezone' => 'UTC',
            // Hanya diarahkan ke penyedia yang benar-benar mendukung mode JSON.
            'request' => ['provider' => ['require_parameters' => true]],
            // Identitas aplikasi yang disarankan OpenRouter; tanpa data pribadi.
            'headers' => ['HTTP-Referer' => 'https://dexsim.tune-in.trade', 'X-Title' => 'DEX Simulator'],
        ],
        'xai' => [
            'key' => env('XAI_API_KEY'),
            'base_url' => 'https://api.x.ai/v1',
            // Non-reasoning: tanpa token "berpikir" yang ikut ditagih, cukup untuk sentimen & ringkasan.
            'model' => env('XAI_MODEL', 'grok-4.20-0309-non-reasoning'),
            // Berbayar per token: batas harian sekaligus membatasi biaya.
            'max_per_minute' => (int) env('XAI_MAX_PER_MINUTE', 30),
            'max_per_day' => (int) env('XAI_MAX_PER_DAY', 100),
        ],
        // Model lokal lewat Ollama, khusus development: VPS tidak bisa mengakses laptop dan tidak punya GPU.
        'ollama' => [
            'enabled' => env('APP_ENV') === 'local',
            'key' => 'ollama', // Wajib ada untuk klien; Ollama mengabaikannya.
            'base_url' => env('OLLAMA_BASE_URL', 'http://127.0.0.1:11434/v1'),
            'model' => env('OLLAMA_MODEL', 'gemma4:12b'),
            'max_per_minute' => (int) env('OLLAMA_MAX_PER_MINUTE', 30),
            'max_per_day' => (int) env('OLLAMA_MAX_PER_DAY', 5000),
            'timeout' => (int) env('OLLAMA_TIMEOUT', 180),
            // Tanpa mode thinking: jawaban JSON pendek jauh lebih cepat.
            'request' => ['reasoning_effort' => 'none'],
        ],
        'mistral' => [
            'key' => env('MISTRAL_API_KEY'),
            'base_url' => 'https://api.mistral.ai/v1',
            // Alias "latest" mengikuti versi terbaru dan mendukung mode JSON.
            'model' => env('MISTRAL_MODEL', 'mistral-small-latest'),
            // Paket gratis Experiment: sekitar 1 request per detik; batas harian ini batas aplikasi sendiri.
            'max_per_minute' => (int) env('MISTRAL_MAX_PER_MINUTE', 20),
            'max_per_day' => (int) env('MISTRAL_MAX_PER_DAY', 500),
        ],
        'openai' => [
            'key' => env('OPENAI_API_KEY'),
            'base_url' => 'https://api.openai.com/v1',
            'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
            'max_per_minute' => (int) env('OPENAI_MAX_PER_MINUTE', 30),
            'max_per_day' => (int) env('OPENAI_MAX_PER_DAY', 250),
        ],
        // Ringkasan AI dibuat ulang jika rekomendasi berubah, ringkasan lebih tua dari ini (dihitung sejak ditulis),
        // atau skor akhir bergeser sebanyak ini atau lebih sejak ringkasan ditulis.
        'summary_ttl_minutes' => 180,
        // Ringkasan AI hanya untuk Buy dan Strong Buy; rekomendasi lain memakai template. HOLD memakan sekitar
        // separuh ringkasan AI (8-11 Nov), padahal tidak ada keputusan beli di sana.
        'summary_ai_bullish_only' => (bool) env('AI_SUMMARY_BULLISH_ONLY', true),
        'summary_refresh_score_change' => 5,
    ],

    /*
    |--------------------------------------------------------------------------
    | Analisis & sinyal
    |--------------------------------------------------------------------------
    */

    /*
    | Notifikasi Telegram. Bot diatur admin (Admin → Pengaturan → Telegram); tiap pengguna
    | menghubungkan chat-nya sendiri dengan kode unik di Profil → Telegram.
    */
    // Akun sistem yang otomatis mengikuti SETIAP sinyal baru dengan nominal tetap (limit + SL/TP sinyal),
    // supaya win rate & P&L aplikasi terukur apa adanya, termasuk fee dan slippage.
    // Seleksi akun sistem (rancangan disetujui pemilik 28 Nov 2026, docs/RANCANGAN_SELEKSI_AKUN.md di repo bersama):
    // akun auto-follow aktif kalau lot selesai versi strategi sekarang >= min_trades, profit (lot versi ini, % modal awal)
    // > min_return_pct (pemilik 29 Nov 2026; win rate hanya ditampilkan), rata-rata R per lot >= min_avg_r, dan drawdown
    // terealisasi < max_drawdown_pct %, semuanya dari lot/posisi selesai (pemilik 3 Des 2026); rugi berjalan yang masih
    // terbuka < max_open_loss_pct % modal. Bisa diubah di Admin -> Pengaturan.
    'selection' => [
        'min_trades' => 30,
        'min_return_pct' => 0.0,
        'min_avg_r' => 0.1,
        'max_drawdown_pct' => 15.0,
        // Rugi posisi yang masih terbuka (profit berjalan) paling dalam, % modal (pemilik 3 Des 2026).
        'max_open_loss_pct' => 10.0,
    ],

    /*
    |--------------------------------------------------------------------------
    | Akun strategi (dari FutureSim)
    |--------------------------------------------------------------------------
    |
    | Strategi long FutureSim dijalankan di candle DEX sebagai akun kertas (pemilik, 28 Nov 2026): semua token yang
    | punya candle, posisi kertas dengan biaya DEX (fee simulator, price impact, gas per jaringan). Short tidak ada
    | (swap DEX tidak bisa short): akun tren hanya memegang saat di atas SMA50. Ukuran seperti auto-follow: rugi di
    | stop termasuk biaya = risk_pct % ekuitas, maksimal max_position_pct % ekuitas dan max_liquidity_pct % pool;
    | tanpa stop stopless_share x ekuitas (seperti margin_share FutureSim). Token baru dimasuki hanya bila
    | likuiditasnya >= min_liquidity_usd dan candle jam terakhirnya sudah tersimpan.
    |
    */
    'strategy_accounts' => [
        'enabled' => (bool) env('STRATEGY_ACCOUNTS_ENABLED', true),
        'starting_balance' => 10000.0,
        'risk_pct' => 0.5,
        'max_position_pct' => 25.0,
        'max_liquidity_pct' => 0.25,
        'stopless_share' => 0.1,
        'max_positions' => 10,
        'min_liquidity_usd' => 50_000,
        // Without Ethereum (owner, 28 Nov): its gas of 0.25 USD per swap is more than the 1.5% target on a first order of ~13 USD.
        'martingale' => ['tokens' => 10, 'step_pct' => 0.02, 'multiplier' => 1.5, 'adds' => 8, 'take_profit_pct' => 0.015, 'exclude_chains' => ['ethereum']],
        // Shadow martingale_atr10 (owner, 5 Dec 2026): the same rounds on tokens with a daily ATR(14) of at most 10%, sold
        // 25% below the first price.
        'martingale_atr' => ['max_atr_pct' => 10.0, 'stop_pct' => 0.25],
        'strategies' => [
            'three_layer_tp2r' => ['class' => ThreeLayerTp2r::class, 'label' => 'Entry 3 lapis long, TP 2R, saat BTC > SMA50', 'kind' => 'main'],
            'three_layer_any' => ['class' => ThreeLayerAnyMarket::class, 'label' => 'Entry 3 lapis long, TP 2R, semua kondisi BTC', 'kind' => 'shadow'],
            'btc_trend' => ['class' => TrendLong::class, 'label' => 'BTC (cbBTC) saat close harian di atas SMA50', 'kind' => 'shadow'],
            'eth_btc_trend' => ['class' => EthBtcTrendLong::class, 'label' => 'ETH (WETH) saat BTC di atas SMA50', 'kind' => 'shadow'],
            'eth_trend' => ['class' => EthTrendLong::class, 'label' => 'ETH (WETH) saat ETH di atas SMA50', 'kind' => 'shadow'],
            'engulfing_4h' => ['class' => EngulfingFourHour::class, 'label' => 'Engulfing 4 jam long + BTC di atas EMA200', 'kind' => 'experiment'],
            'swing_fib_4h' => ['class' => SwingFibonacciLong::class, 'label' => 'Swing Fibonacci 4 jam, long saat BTC > SMA50', 'kind' => 'experiment'],
            'ttm_squeeze_long' => ['class' => TtmSqueezeLong::class, 'label' => 'TTM squeeze 4 jam BUY + volume 2x, BTC > SMA50', 'kind' => 'experiment'],
            'willy_momentum_long' => ['class' => WillyMomentumLong::class, 'label' => 'Willy momentum 4 jam BUY, BTC > SMA50', 'kind' => 'experiment'],
            'willy_half_be' => ['class' => WillyMomentumHalfBreakeven::class, 'label' => 'Willy momentum, separuh di 0,5R + stop ke harga masuk', 'kind' => 'shadow'],
            'willy_be_1r' => ['class' => WillyMomentumBreakeven::class, 'label' => 'Willy momentum, stop ke harga masuk di 1R', 'kind' => 'shadow'],
            'willy_h4' => ['class' => WillyMomentumH4::class, 'label' => 'Willy momentum + close 4 jam di atas SMA50 4 jam', 'kind' => 'shadow'],
            'ichimoku_4h' => ['class' => IchimokuLong::class, 'label' => 'Ichimoku 4 jam BUY (tembus awan), BTC > SMA50', 'kind' => 'experiment'],
            'martingale_long' => ['class' => MartingaleLong::class, 'label' => 'Martingale long 2% × 1,5 × 8, TP 1,5% (10 token terlikuid)', 'kind' => 'experiment'],
            'martingale_atr10' => ['class' => MartingaleAtr::class, 'label' => 'Martingale, hanya token ATR harian ≤ 10%, stop 25% di bawah harga pertama', 'kind' => 'shadow'],
            // Supertrend (10, 3) daily BUY (owner, 29 Nov 2026), as FutureSim's; no EMA200 variant (too little history).
            'supertrend_1d' => ['class' => SupertrendDaily::class, 'label' => 'Supertrend (10, 3) harian', 'kind' => 'experiment'],
            'supertrend_1d_btc' => ['class' => SupertrendDailyBtc::class, 'label' => 'Supertrend harian, BTC > SMA50', 'kind' => 'shadow'],
            'hold_btc' => ['class' => HoldBtc::class, 'label' => 'Tahan BTC (cbBTC, pembanding)', 'kind' => 'benchmark'],
        ],
    ],

    'autofollow' => [
        'enabled' => (bool) env('AUTO_FOLLOW_ENABLED', true),
        // Nominal tetap saat risk_pct = 0; juga ukuran acuan biaya pada hasil R bersih sinyal.
        'amount_usd' => (float) env('AUTO_FOLLOW_AMOUNT_USD', 100),
        // Maksimal posisi terbuka + order beli menunggu (0 = tanpa batas).
        // v5 (12 Nov): 4 posisi x risiko 0,5% = total risiko terbuka 2% (sebelumnya 3 x 1%).
        'max_open_positions' => (int) env('AUTO_FOLLOW_MAX_OPEN', 4),
        // Rugi terealisasi per hari (WIB), dalam % ekuitas, sebelum pembelian baru dijeda (0 = tanpa batas).
        'max_daily_loss_pct' => (float) env('AUTO_FOLLOW_MAX_DAILY_LOSS_PCT', 3.0),
        // Rugi saat kena stop, dalam % ekuitas.
        'risk_pct' => (float) env('AUTO_FOLLOW_RISK_PCT', 0.5),
        'max_position_pct' => 25.0,
        // Order dibatasi % likuiditas pool supaya slippage tetap kecil.
        'max_liquidity_pct' => 0.25,
        // Gas per swap (USD) yang dibayar akun auto-follow per jaringan, di atas fee 0,3%. Pada 8 Nov 2026 swap
        // di Ethereum sekitar $0,04 (Etherscan, 0,054 gwei) dan di BNB Chain $0,007 (BscScan); Solana di bawah
        // 1 sen. Ethereum dibuat lebih tinggi karena gas-nya bisa melonjak berkali lipat saat ramai.
        'gas_usd' => [
            'solana' => (float) env('AUTO_FOLLOW_GAS_SOLANA', 0.01),
            'bsc' => (float) env('AUTO_FOLLOW_GAS_BSC', 0.01),
            'ethereum' => (float) env('AUTO_FOLLOW_GAS_ETHEREUM', 0.25),
            'base' => (float) env('AUTO_FOLLOW_GAS_BASE', 0.01),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Monitoring eksternal
    |--------------------------------------------------------------------------
    |
    | heartbeat_url: URL ping Healthchecks.io (https://hc-ping.com/<uuid>). Diping
    | app:heartbeat tiap 5 menit; jika ping berhenti (server/scheduler mati) atau
    | melapor /fail (database, Redis, Horizon bermasalah), Healthchecks.io mengirim
    | peringatan ke Telegram. Endpoint /health dipantau dari luar oleh UptimeRobot.
    |
    */

    'monitoring' => [
        'heartbeat_url' => env('HEARTBEAT_URL'),
        // Read-only API key UptimeRobot: status, uptime & downtime monitor tampil di Admin → General Information.
        'uptimerobot_key' => env('UPTIMEROBOT_API_KEY'),
        // Scheduler dianggap mati jika tidak ada tugas terjadwal selesai selama ini.
        'scheduler_stale_minutes' => 10,
        // Pemantauan container dari host (deploy/monitor.sh). String: pilihan dropdown di Admin → Pengaturan.
        'container_interval_seconds' => (string) env('MONITOR_INTERVAL_SECONDS', '15'),
        'container_token' => env('MONITOR_TOKEN'),
        'container_retention_days' => 7,
    ],

    // Running text dan notifikasi melayang: whale di bawah nilai ini tidak dinotifikasi.
    'feed' => [
        'whale_min_usd' => (int) env('FEED_WHALE_MIN_USD', 100000),
    ],

    'telegram' => [
        'enabled' => (bool) env('TELEGRAM_ENABLED', false),
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'link_code_ttl_minutes' => 15,
        // Tombol nominal (USD) di bawah pesan sinyal untuk beli langsung dari Telegram.
        'buy_presets' => [25, 50, 100],
        // Bawaan preferensi tiap pengguna (bisa diubah sendiri di Profil → Notifikasi).
        'defaults' => [
            'signals' => true,
            'signal_updates' => true,
            'risk' => true,
            'watchlist' => false,
            'system' => true,
            'daily_summary' => true,
            // BUY = Buy & Strong Buy, STRONG_BUY = hanya Strong Buy.
            'signal_min' => 'BUY',
            'daily_summary_hour' => 21,
            // Jam tenang (WIB): pesan non-darurat masuk tanpa bunyi. Sama = nonaktif.
            'quiet_start_hour' => 23,
            'quiet_end_hour' => 6,
        ],
    ],

    'analysis' => [
        // Naikkan saat logika strategi berubah (perubahan bobot/ambang otomatis menambah hash di versi).
        'strategy_version' => 'v9',
        'timeframe' => '1h',
        'trend_timeframe' => '4h',
        'weights' => [
            'technical' => 0.35,
            'onchain' => 0.20,
            'whale' => 0.15,
            'sentiment' => 0.15,
            'fundamental' => 0.15,
        ],
        // Skor akhir minimum per rekomendasi (dicek dari atas).
        'thresholds' => [
            'STRONG_BUY' => 72,
            'BUY' => 60,
            'HOLD' => 42,
            'SELL' => 30,
        ],
        // Skor on-chain di bawah ini = token berisiko, tidak pernah direkomendasikan beli.
        'min_onchain_score' => 40,
        // Likuiditas turun lebih dari ini dalam 24 jam = peringatan rug pull.
        'rug_liquidity_drop_pct' => 40,
        // Target dalam kelipatan risiko (R = entry - stop loss).
        'tp_r_multiples' => [1.5, 2.5, 4.0],
        // Jarak stop (%) di bawah ini tidak jadi sinyal: biaya memakan hasilnya (backtest 90 hari: -126R dari 464 trade).
        'min_stop_pct' => (float) env('SIGNAL_MIN_STOP_PCT', 4.0),
        'sl_atr_min' => 1.0,
        'sl_atr_max' => 3.0,
        'signal_entry_expiry_hours' => 12,
        'signal_max_hours' => 72,
        // Catatan bayangan calon aturan v5 (keluar saat rekomendasi tidak lagi Buy/Strong Buy), tanpa mengubah
        // trading. Hanya sinyal yang entry setelah waktu ini (UTC) yang terpantau penuh sejak awal.
        'shadow_exit_since' => env('SIGNAL_SHADOW_EXIT_SINCE', '2026-11-07 13:00:00'),
        // Varian "dua kali berturut-turut tidak Buy" baru tercatat sejak deploy-nya.
        'shadow_second_since' => env('SIGNAL_SHADOW_SECOND_SINCE', '2026-11-07 16:45:00'),
        // Calon aturan dari studi dump 13 Nov 2026 (dex/review/hasil-13nov-dump.md): lewati sinyal pada pair yang
        // umurnya di bawah sekian hari. Hanya dicatat; diukur pada sinyal yang entry sejak waktu ini (UTC).
        'shadow_young_pair_days' => 14,
        'shadow_young_pair_since' => env('SIGNAL_SHADOW_YOUNG_PAIR_SINCE', '2026-11-13 16:00:00'),
        // Hubungan token dengan BTC (studi 15 Nov 2026, dex/review/hasil-15nov-btc.md): korelasi dan beta return 1 jam
        // selama sekian jam sebelum analisa. Calon aturan A melewati token yang ikut BTC (korelasi minimal ambang)
        // saat tren 4 jam BTC tidak naik; catatan B hanya mengambil pengikut BTC saat tren 4 jam BTC naik.
        // Hanya dicatat; diukur pada sinyal yang entry sejak waktu ini (UTC).
        'btc_relation_hours' => 72,
        'btc_relation_min_hours' => 40,
        'shadow_btc_corr' => [0.3, 0.1],
        'shadow_btc_since' => env('SIGNAL_SHADOW_BTC_SINCE', '2026-11-15 12:00:00'),
        // Owner's candle confirmation (16 Nov 2026), measured as a shadow from stored 1h candles: the last
        // closed hour before entry must be a solid green candle (body >= half its range, upper wick <= a
        // quarter) closing above the previous hour's high, with volume at least this multiple of its 20-hour
        // average. Computed at report time, so signals since the date below count even before it was built.
        'shadow_candle_since' => env('SIGNAL_SHADOW_CANDLE_SINCE', '2026-11-07 13:00:00'),
        'shadow_candle_volume' => 1.5,
        // Owner's chandelier exit (16 Nov 2026): no targets, the stop starts at the signal's stop and rises to
        // the highest high since entry minus this multiple of the 4h ATR(14) at each 4h close, never down.
        // Checked on 1h candles for at most shadow_atr_max_days after entry (17 Nov 2026, as SpotSim's ATR account);
        // a signal whose stop has not been hit by then, or by the last stored candle, is valued at that close.
        'shadow_atr_since' => env('SIGNAL_SHADOW_ATR_SINCE', '2026-11-07 13:00:00'),
        // Owner, 18 Nov 2026 (AIA and ARIA re-entered 1.5-2 hours after a stop): skip a new signal on a token whose
        // last signal hit its stop within this many hours. Computed from stored signals at report time.
        'shadow_stop_cooldown_hours' => [12, 24, 48],
        'shadow_stop_cooldown_since' => env('SIGNAL_SHADOW_STOP_COOLDOWN_SINCE', '2026-11-07 13:00:00'),
        // Owner, 18 Nov 2026 (AIA and ARIA losers entered after a 1h pop without a 15m confirmation): the same
        // candle check on 15m candles, as a filter on the last 15m candle before entry and as a later entry at the
        // close of the first confirmed 15m candle within the entry window. Computed from stored 15m candles.
        'shadow_candle_15m_since' => env('SIGNAL_SHADOW_CANDLE_15M_SINCE', '2026-11-07 13:00:00'),
        'shadow_atr_multiplier' => 3.0,
        'shadow_atr_max_days' => 30,
        // GeckoTerminal leaves out periods without trades, and the price of a pool only moves on a trade, so a missing
        // candle usually means nothing happened (17 Nov 2026: 236 of 291 gaps around signals open at the close before
        // them). A candle-based shadow is marked as gappy only when the price jumped across a gap by more than this
        // share: data that may really be missing. Shown beside the result, not left out of it.
        'shadow_gap_jump' => 0.02,
        // v4: Buy (bukan Strong Buy) ditahan bila harga sudah naik lebih dari ini dalam 24 jam, atau entry kurang dari
        // sekian persen di bawah puncak 24 jam; di v3 sinyal seperti itu kebanyakan langsung kena stop. Backtest yang
        // hanya memakai masa token di Market (4 Nov): keduanya +0,11R PF 1,26, v3 -0,24R PF 0,62. Null = nonaktif.
        'buy_max_rise_24h_pct' => 15.0,
        'buy_min_below_high_24h_pct' => 5.0,
        // v5 (review 12 Nov): hanya rekomendasi ini yang membuat sinyal; Buy tetap dianalisa dan tampil sebagai pantauan.
        // Semua sinyal tertutup s.d. 12 Nov: Buy -0,46R/sinyal (n=114, rugi di setiap periode), Strong Buy +0,07R (n=43).
        'signal_recommendations' => ['STRONG_BUY'],
        // v6 (12 Nov): tidak ada rekomendasi beli bila 10 holder teratas memegang sebanyak ini atau lebih (cek keamanan
        // terakhir). Strong Buy sejak 29 Okt: sinyal live < 20% +0,50R (n=25) lawan >= 20% -0,55R (n=19); putar ulang
        // 89 analisa +0,09R lawan -0,54R, di kedua paruh waktu. Tanpa data holder, aturan ini dilewati. 0 = nonaktif.
        'max_top10_holder_pct' => (float) env('SIGNAL_MAX_TOP10_HOLDER_PCT', 20.0),
        // v7 (review 21 Nov 2026, 32 v6 signals, all in a falling BTC and extreme fear): an entered signal closes at the
        // first analysis that is no longer Buy or Strong Buy (-16.44R to -6.90R; winners +8.40R to +1.91R), and a
        // Strong Buy scoring this much or more makes no signal (v3, v4, v6: -0.63R per signal, n=27). With both:
        // -4.31R. Retest when the market turns (docs/UJI_ULANG_PASAR_NAIK.md). 0 = no score limit.
        'exit_on_downgrade' => (bool) env('SIGNAL_EXIT_ON_DOWNGRADE', true),
        'strong_buy_max_score' => (int) env('SIGNAL_STRONG_BUY_MAX_SCORE', 77),
        // v8 (review v7 26 Nov 2026, owner): a Strong Buy makes a signal only when the token's previous analysis, at
        // most this many minutes earlier (analyses run every 15 minutes), was Buy or Strong Buy too. The rest is
        // followed as shadow `first_buy`. Shadow "Hanya entry yang analisa sebelumnya juga Buy": v6 +11,36R (32
        // signals), v7 +1,12R (31; the 16 kept +3,97R). 0 = off.
        // v9 (review v8 30 Nov 2026, owner): off. The Strong Buys v8 skipped did better than the ones it took (-0.09R
        // against -0.19R per signal with the same exit, 29 each); v8 itself is followed as shadow `v8_rule`.
        'previous_buy_max_minutes' => (int) env('SIGNAL_PREVIOUS_BUY_MAX_MINUTES', 0),
        'shadow_v8_previous_minutes' => 20,
        // v9 (owner, 30 Nov 2026): no signal from a Strong Buy on a token that follows BTC (correlation of 1h returns over
        // 72 hours at least this much) while BTC's 4h trend is known and not up; kept as shadow `btc_follower`. Unknown
        // correlation or trend: the signal is made. Shadow of the same rule improved both samples: v7 +0.90R over 31
        // signals, v8 +6.76R over 30 (the 10 left +1.00R). 0 = off.
        'btc_follower_skip_corr' => (float) env('SIGNAL_BTC_FOLLOWER_SKIP_CORR', 0.1),
        // Harga kutipan token (DexScreener) yang lebih dari persen ini di luar dua candle 15 menit terakhir diganti close
        // candle (30 Nov 2026: ZRO dikutip 4,50-4,63 saat candle 1,11-1,14). Lebar, karena candle terakhir yang tersimpan
        // bisa berumur 25 menit dan token meme sungguh bisa bergerak 5-20% dalam waktu itu (sekitar 40 analisa per hari
        // lewat 5%); yang ditangkap hanya kutipan rusak. 0 mematikan. Tidak ikut label versi.
        'price_candle_tolerance_pct' => 50,
    ],

    /*
    |--------------------------------------------------------------------------
    | Token Baru (26 Nov 2026, hanya pencatatan)
    |--------------------------------------------------------------------------
    |
    | Pool berumur di bawah 24 jam dicatat terpisah dari Market: candle 5 menit sendiri dari snapshot DEX Screener tiap
    | menit, dan trade kertas strategi New Token Hunter (dex/new_token_hunter/). Tidak ada sinyal, order, atau
    | auto-follow. Uji 26 Nov pada 270 pair muda tidak menemukan keunggulan (dex/review/new-token-hunter/hasil-26nov.md);
    | data ini untuk menilai ulang ke depan. Beban: DEX Screener 1 request per 30 pair per menit, GeckoTerminal
    | new_pools 1 request per jaringan tiap 30 menit, GoPlus paling banyak 1 cek per menit.
    |
    */

    'new_pairs' => [
        'enabled' => (bool) env('NEW_PAIRS_ENABLED', true),
        // Jaringan untuk GeckoTerminal new_pools (nama chain aplikasi). Pair muda dari discovery dicatat di semua chain.
        'networks' => ['solana', 'bsc', 'base'],
        'max_age_hours' => 24,
        // Di bawah umur ini pool hanya dipantau (TOO_EARLY di dokumen), belum boleh entry.
        'min_entry_age_minutes' => 5,
        'min_liquidity_usd' => 10_000,
        // Trade kertas tidak dibuka di bawah harga ini: kolom harga menyimpan 18 desimal, jadi 1e-12 masih punya 6 angka
        // bermakna. Sebelum 29 Nov 2026 harga 1e-19 tersimpan 0 dan membuat langkah akhir pemantauan gagal tiap menit.
        'min_price_usd' => 1e-12,
        // Pair yang dipantau sekaligus; pair baru ditolak saat penuh.
        'max_tracked' => (int) env('NEW_PAIRS_MAX_TRACKED', 150),
        'bar_seconds' => 300,
        'bars_retention_days' => 60,
        // Tanpa data DEX Screener selama ini, pemantauan pair berhenti (trade terbuka ditutup di harga terakhir).
        'no_data_minutes' => 60,
        'security_attempts' => 3,
        'max_sell_tax_pct' => 10.0,
        // Trade kertas, seperti uji 26 Nov: TP +20/+40/+70% sepertiga tiap TP, stop 15% (ke entry setelah TP1),
        // paling lama 24 jam, biaya pulang-pergi 2% dikurangkan dari hasil. Keluar juga bila likuiditas tinggal 20%.
        'stop_pct' => 15.0,
        'take_profit_pct' => [20.0, 40.0, 70.0],
        'max_hold_hours' => 24,
        'round_trip_cost_pct' => 2.0,
        'liquidity_exit_ratio' => 0.2,
        // Laporan saja: trade yang rugi sebesar ini atau lebih dihitung kena rug (harga jatuh di antara dua sampel,
        // stop tidak sempat; hari pertama 27 Nov: 189 dari 212 stop keluar di -90% atau lebih buruk).
        'rug_loss_pct' => 50.0,
        'early' => [
            'window_minutes' => 60,
            'min_volume_m5' => 2_000,
            'min_volume_h1' => 10_000,
            'min_txns_m5' => 20,
            'min_buy_sell_ratio' => 1.2,
            'max_change_m5_pct' => 30.0,
        ],
        'breakout' => ['lookback_bars' => 12, 'volume_multiplier' => 1.5, 'min_volume' => 2_000, 'max_extension' => 1.15],
        'pullback' => ['lookback_bars' => 12, 'impulse' => 1.3, 'touch' => 1.03, 'min_volume' => 2_000],
    ],

];
