<?php

return [

    'businessquant' => [
        'api_key' => env('BUSINESSQUANT_API_KEY'),
        'base_url' => env('BUSINESSQUANT_BASE_URL', 'https://data.businessquant.com'),
    ],

    'fmp' => [
        'api_key' => env('FMP_API_KEY'),
        'base_url' => env('FMP_BASE_URL', 'https://financialmodelingprep.com/api/v3'),
    ],

    'nse' => [
        'base_url' => env('NSE_BASE_URL', 'https://www.nseindia.com'),
        'archive_base_url' => env('NSE_ARCHIVE_BASE_URL', 'https://nsearchives.nseindia.com'),
        'user_agent' => env('NSE_USER_AGENT', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36'),
    ],

    'yahoo' => [
        'base_url' => env('YAHOO_BASE_URL', 'https://query1.finance.yahoo.com/v8/finance/chart'),
    ],

    'benchmark' => [
        'symbol' => env('MARKET_SCREENR_BENCHMARK_SYMBOL', '^CRSLDX'),
        'fallback_symbol' => env('MARKET_SCREENR_BENCHMARK_FALLBACK', '^NSEI'),
        'label' => 'Nifty 500',
    ],

    'catalysts' => [
        'bse_url' => env('BSE_ANNOUNCEMENTS_URL', 'https://api.bseindia.com/BseIndiaAPI/api/AnnSubCategoryGetData/w'),
        'nse_url' => env('NSE_ANNOUNCEMENTS_URL', 'https://www.nseindia.com/api/corporate-announcements'),
        'lookback_days' => (int) env('MARKET_SCREENR_CATALYST_DAYS', 30),
    ],

    'family' => [
        'enabled' => (bool) env('FAMILY_OFFICE_ENABLED', env('APP_ENV', 'production') === 'local'),
        'demo_mode' => (bool) env('FAMILY_OFFICE_DEMO_MODE', false),
        'data_dir' => env('FAMILY_OFFICE_DATA_DIR') ?: storage_path('app/private/family'),
        'auth_user' => env('FAMILY_OFFICE_AUTH_USER'),
        'auth_pass' => env('FAMILY_OFFICE_AUTH_PASS'),
        'tax' => [
            'sec_112a_exemption_inr' => 125000,
            'ltcg_rate_with_cess' => 0.13,   // 12.5% + 4% health & education cess
            'stcg_rate_with_cess' => 0.208,  // 20% + 4% health & education cess
            'full_service_brokerage_pct' => 0.50,
            'negotiated_brokerage_pct' => 0.10,
            'discount_brokerage_pct' => 0.00,
        ],
        // Generic Indian corporate-group taxonomy (overridable via private family_rules.json)
        'corporate_groups' => [
            'ADANIENT' => 'Adani Group',
            'ADANIPORTS' => 'Adani Group',
            'ADANIPOWER' => 'Adani Group',
            'ADANIGREEN' => 'Adani Group',
            'ATGL' => 'Adani Group',
            'AWL' => 'Adani Group',
            'AMBUJACEM' => 'Adani Group',
            'TCS' => 'Tata Group',
            'TATAPOWER' => 'Tata Group',
            'TATACONSUM' => 'Tata Group',
            'TATAMOTORS' => 'Tata Group',
            'TATASTEEL' => 'Tata Group',
            'TITAN' => 'Tata Group',
            'TRENT' => 'Tata Group',
            'VOLTAS' => 'Tata Group',
            'HDFCBANK' => 'HDFC Group',
            'HDFCLIFE' => 'HDFC Group',
            'HDFCAMC' => 'HDFC Group',
            'HDFCSML250' => 'HDFC Group',
            'RELIANCE' => 'Reliance Group',
            'JIOFIN' => 'Reliance Group',
            'SBIN' => 'PSU Banks',
            'PNB' => 'PSU Banks',
            'BANKBARODA' => 'PSU Banks',
            'CANBK' => 'PSU Banks',
            'UNIONBANK' => 'PSU Banks',
            'IOB' => 'PSU Banks',
            'BHARTIARTL' => 'Bharti Group',
            'IDEA' => 'Aditya Birla / Telecom',
            'HINDALCO' => 'Aditya Birla Group',
            'ULTRACEMCO' => 'Aditya Birla Group',
            'GRASIM' => 'Aditya Birla Group',
            'BAJFINANCE' => 'Bajaj Group',
            'BAJAJFINSV' => 'Bajaj Group',
            'BAJAJ-AUTO' => 'Bajaj Group',
            'M&M' => 'Mahindra Group',
            'SUNPHARMA' => 'Sun Pharma Group',
        ],
        'sector_normalization' => [
            'banking' => 'BFSI',
            'banking (psu)' => 'BFSI',
            'banking (private)' => 'BFSI',
            'financial services' => 'BFSI',
            'bfsi' => 'BFSI',
            'capital markets' => 'BFSI',
            'cables & cap goods' => 'Cap Goods & T&D',
            'cap goods & t&d' => 'Cap Goods & T&D',
            'cap goods' => 'Cap Goods & T&D',
            'power t&d (sme)' => 'Cap Goods & T&D',
            'power & renewables' => 'Power & Utilities',
            'power utility' => 'Power & Utilities',
            'power' => 'Power & Utilities',
            'auto-tech' => 'Auto & Ancillaries',
            'auto' => 'Auto & Ancillaries',
            'export textiles' => 'Textiles & Apparel',
            'export apparel' => 'Textiles & Apparel',
            'it (etf)' => 'IT & Tech',
            'it / geospatial' => 'IT & Tech',
            'it' => 'IT & Tech',
            'b2b tech' => 'Internet & Consumer Tech',
            'consumer tech' => 'Internet & Consumer Tech',
            'metals & recycling' => 'Metals & Materials',
            'metals' => 'Metals & Materials',
            'specialty chem' => 'Chemicals',
            'pharma' => 'Pharma & Healthcare',
            'healthcare' => 'Pharma & Healthcare',
            'infra & ports' => 'Infra & Logistics',
            'infra' => 'Infra & Logistics',
            'telecom' => 'Telecom',
            'fmcg' => 'FMCG',
            'ems' => 'EMS & Electronics',
            'etf' => 'Diversified ETFs',
        ],
    ],

    'http' => [
        'timeout' => (int) env('MARKET_SCREENR_HTTP_TIMEOUT', 8),
        'connect_timeout' => (int) env('MARKET_SCREENR_HTTP_CONNECT_TIMEOUT', 3),
    ],

    'screener_ingest' => [
        'enabled' => (bool) env('SCREENER_INGEST_ENABLED', false),
        'python_path' => env('SCREENER_PYTHON_PATH', 'python3'),
        'script_path' => base_path('services/screener-ingest/ingest.py'),
        'cache_dir' => env('SCREENER_CACHE_DIR', storage_path('app/private/screener-cache')),
        'cache_max_age_hours' => (float) env('SCREENER_CACHE_MAX_AGE_HOURS', 12),
        'delay_seconds' => (float) env('SCREENER_INGEST_DELAY', 1.5),
        'timeout' => (int) env('SCREENER_INGEST_TIMEOUT', 15),
    ],

    /*
    | Cheapest LLM + web search for personal use: Gemini Flash with Google Search grounding.
    | Get a key at https://aistudio.google.com/apikey (free tier is usually enough).
    */
    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        // 2.0 Flash was shut down June 2026; 2.5 Flash is the free-tier default.
        'model' => env('GEMINI_MODEL', 'gemini-2.5-flash'),
        // Visible answer + thinking share this budget; 1200 was truncating briefs.
        'max_output_tokens' => (int) env('GEMINI_MAX_OUTPUT_TOKENS', 8192),
        // Keep thinking small so most tokens go to the written answer.
        'thinking_budget' => (int) env('GEMINI_THINKING_BUDGET', 1024),
    ],

    'default_weights' => [
        'business_quality' => 25,
        'sector_tailwind' => 20,
        'valuation' => 20,
        'correction' => 15,
        'momentum' => 10,
        'results_quality' => 10,
    ],

    'sync' => [
        'india_universe_at' => '20:30',
        'india_fundamentals_at' => '21:00',
        'us_fundamentals_at' => '06:00',
        'mtf_list_day' => 2, // monthly on 2nd
        'scores_at' => '22:30',
        'bootstrap_company_limit' => (int) env('MARKET_SCREENR_BOOTSTRAP_LIMIT', 20),
        'price_history_years' => (int) env('MARKET_SCREENR_PRICE_HISTORY_YEARS', 2),
        // Measured locally ~4–5s/stock (Screener.in + Yahoo). Used for ETA hints.
        'seconds_per_stock_estimate' => (float) env('MARKET_SCREENR_SECONDS_PER_STOCK', 4.5),
    ],

    /*
    | ~220 liquid large/mid/small-cap NSE names across major Indian growth themes.
    | screener:discover & screener:enrich prioritize these for momentum & sector breadth.
    */
    'preferred_nse_symbols' => [
        // Nifty heavyweights & core compounders
        'RELIANCE', 'TCS', 'HDFCBANK', 'INFY', 'ICICIBANK', 'HINDUNILVR', 'ITC',
        'SBIN', 'BHARTIARTL', 'KOTAKBANK', 'LT', 'AXISBANK', 'ASIANPAINT', 'MARUTI',
        'TITAN', 'SUNPHARMA', 'WIPRO', 'ULTRACEMCO', 'NESTLEIND', 'BAJFINANCE',
        'POWERGRID', 'NTPC', 'ONGC', 'TATASTEEL', 'JSWSTEEL', 'HCLTECH', 'TECHM',
        'ADANIENT', 'ADANIPORTS', 'BAJAJFINSV', 'BAJAJ-AUTO', 'HEROMOTOCO', 'EICHERMOT',
        'M&M', 'TATAMOTORS', 'INDUSINDBK', 'HDFCLIFE', 'SBILIFE', 'CIPLA', 'DRREDDY',
        'DIVISLAB', 'APOLLOHOSP', 'GRASIM', 'HINDALCO', 'COALINDIA', 'BPCL', 'IOC',
        'BRITANNIA', 'TATACONSUM', 'JINDALSTEL', 'VEDL', 'TRENT', 'DMART', 'PIDILITIND',
        // Defence, Aerospace & Railways
        'BEL', 'HAL', 'MAZDOCK', 'COCHINSHIP', 'GRSE', 'BDL', 'DATAPATTNS', 'PARAS',
        'SOLARINDS', 'ASTRAMICRO', 'ZEN', 'RVNL', 'IRCON', 'TITAGARH', 'JWL', 'BEML',
        // Power T&D, Transformers, Cables & Renewables
        'CGPOWER', 'SIEMENS', 'ABB', 'BHEL', 'POWERINDIA', 'GEVT&D', 'TRIL', 'VOLTAMP',
        'APARINDS', 'POLYCAB', 'KEI', 'RRKABEL', 'CUMMINSIND', 'THERMAX', 'TDPS',
        'TATAPOWER', 'TORNTPOWER', 'JSWENERGY', 'NHPC', 'SJVN', 'SUZLON', 'INOXWIND',
        'WAAREEENER', 'PREMIERENE', 'KPI', 'TRANSRAILL', 'SUPREMEPWR',
        // EMS, Semiconductors & Precision Engineering
        'DIXON', 'AMBER', 'KAYNES', 'SYRMA', 'PGEL', 'AVALON', 'CYIENTDLM', 'NETWEB',
        'SCHAEFFLER', 'TIMKEN', 'SKFINDIA', 'BOSCHLTD', 'ELGIEQUIP', 'KPIL', 'KEC',
        'TECHNOE', 'HBLENGINE', 'ELECON', 'ACTIONCONST', 'AIAENG', 'CARBORUNIV',
        // Auto Ancillaries & EV Supply Chain
        'MOTHERSON', 'BHARATFORG', 'SONACOMS', 'UNOMINDA', 'ENDURANCE', 'EXIDEIND',
        'ARE&M', 'PRICOLLTD', 'SANSERA', 'SUPRAJIT', 'CRAFTSMAN', 'GABRIEL', 'TVSMOTOR',
        // Specialty Chemicals, Fluorochem & AgChem
        'SRF', 'NAVINFLUOR', 'DEEPAKNTR', 'PIIND', 'AARTIIND', 'JUBLINGREA', 'FINEORG',
        'CLEAN', 'FLUOROCHEM', 'ATUL', 'VINATIORGA', 'ALKYLAMINE', 'NEOGEN', 'PCBL',
        // Pharma, CDMO & Hospitals
        'LUPIN', 'TORNTPHARM', 'AUROPHARMA', 'AJANTPHARM', 'ABBOTINDIA', 'ALKEM',
        'LAURUSLABS', 'SYNGENE', 'NEULANDLAB', 'SUVENPHAR', 'GLENMARK', 'IPCALAB',
        'JBCHEPHARM', 'MAXHEALTH', 'FORTIS', 'MEDANTA', 'NARAYANA', 'KIMS', 'YATHARTH',
        'RAINBOW', 'LALPATHLAB', 'METROPOLIS',
        // Export Textiles, Apparel & Footwear
        'KPRMILL', 'PGIL', 'GOKEX', 'PAGEIND', 'TRIDENT', 'WELSPUNLIV', 'VARDHACRLC',
        'ARVIND', 'GARFIBRES', 'RAYMOND', 'METROBRAND', 'CAMPUS',
        // Capital Markets, Exchanges, Wealth & Fintech
        'BSE', 'CDSL', 'MCX', 'CAMS', 'KFINTECH', 'ANGELONE', 'NUVAMA', '360ONE',
        'ANANDRATHI', 'IIFLCAPS', 'HDFCAMC', 'NAM-INDIA', 'MOTILALOFS', 'PAYTM',
        'POLICYBZR', 'JIOFIN', 'GROWW',
        // Midcap IT, ER&D & Digital Platforms
        'PERSISTENT', 'COFORGE', 'LTIM', 'MPHASIS', 'OFSS', 'KPITTECH', 'TATAELXSI',
        'LTTS', 'CYIENT', 'ZENSARTECH', 'BSOFT', 'SONATSOFTW', 'NEWGEN', 'KRN',
        'ETERNAL', 'NYKAA', 'INDIAMART', 'NAUKRI', 'AFFLE', 'MAPMYINDIA', 'CEINSYS',
        // PSU Banks, Private Banks & NBFCs
        'BANKBARODA', 'PNB', 'CANBK', 'UNIONBANK', 'INDIANB', 'IDFCFIRSTB', 'FEDERALBNK',
        'KARURVYSYA', 'CHOLAFIN', 'SHRIRAMFIN', 'SUNDARMFIN', 'MUTHOOTFIN', 'MANAPPURAM',
        'BAJAJHFL', 'LICHSGFIN', 'POONAWALLA', 'SBICARD', 'MFSL', 'RECLTD', 'PFC', 'IRFC',
        // Real Estate, Cement, Building Materials & Metals
        'DLF', 'GODREJPROP', 'OBEROIRLTY', 'PRESTIGE', 'LODHA', 'PHOENIXLTD', 'SOBHA',
        'AMBUJACEM', 'SHREECEM', 'DALBHARAT', 'JKCEMENT', 'APLAPOLLO', 'ASTRAL', 'SUPREMEIND',
        'HAVELLS', 'VOLTAS', 'BLUESTARCO', 'CERA', 'KAJARIACER', 'NATIONALUM', 'NMDC', 'GRAVITA',
        // Hotels, Aviation, Consumer & Energy
        'INDIGO', 'INDHOTEL', 'CHALET', 'EIHOTEL', 'LEMONTREE', 'JUBLFOOD', 'DEVYANI',
        'KALYANKJIL', 'TITAN', 'GODREJCP', 'DABUR', 'MARICO', 'COLPAL', 'UNITDSPR', 'RADICO',
        'GAIL', 'PETRONET', 'IGL', 'MGL', 'GSPL', 'OIL', 'IRCTC', 'CONCOR', 'DELHIVERY',
        'CEIGALL', 'NCC', 'PNCINFRA', 'GRINFRA', 'HG', 'KNRCON',
    ],

    /*
    | Fallback when NSE API is unreachable (common on Cloud datacenter IPs).
    | These are liquid NSE large-caps.
    */
    'fallback_nse_symbols' => [
        ['symbol' => 'RELIANCE', 'name' => 'Reliance Industries'],
        ['symbol' => 'TCS', 'name' => 'Tata Consultancy Services'],
        ['symbol' => 'HDFCBANK', 'name' => 'HDFC Bank'],
        ['symbol' => 'INFY', 'name' => 'Infosys'],
        ['symbol' => 'ICICIBANK', 'name' => 'ICICI Bank'],
        ['symbol' => 'HINDUNILVR', 'name' => 'Hindustan Unilever'],
        ['symbol' => 'ITC', 'name' => 'ITC'],
        ['symbol' => 'SBIN', 'name' => 'State Bank of India'],
        ['symbol' => 'BHARTIARTL', 'name' => 'Bharti Airtel'],
        ['symbol' => 'KOTAKBANK', 'name' => 'Kotak Mahindra Bank'],
        ['symbol' => 'LT', 'name' => 'Larsen & Toubro'],
        ['symbol' => 'AXISBANK', 'name' => 'Axis Bank'],
        ['symbol' => 'ASIANPAINT', 'name' => 'Asian Paints'],
        ['symbol' => 'MARUTI', 'name' => 'Maruti Suzuki'],
        ['symbol' => 'TITAN', 'name' => 'Titan Company'],
        ['symbol' => 'SUNPHARMA', 'name' => 'Sun Pharmaceutical'],
        ['symbol' => 'WIPRO', 'name' => 'Wipro'],
        ['symbol' => 'ULTRACEMCO', 'name' => 'UltraTech Cement'],
        ['symbol' => 'NESTLEIND', 'name' => 'Nestle India'],
        ['symbol' => 'BAJFINANCE', 'name' => 'Bajaj Finance'],
    ],

    'fallback_us_symbols' => [
        ['symbol' => 'AAPL', 'name' => 'Apple Inc.', 'sector' => 'Technology'],
        ['symbol' => 'MSFT', 'name' => 'Microsoft Corp.', 'sector' => 'Technology'],
        ['symbol' => 'GOOGL', 'name' => 'Alphabet Inc.', 'sector' => 'Technology'],
        ['symbol' => 'AMZN', 'name' => 'Amazon.com Inc.', 'sector' => 'Consumer'],
        ['symbol' => 'NVDA', 'name' => 'NVIDIA Corp.', 'sector' => 'Technology'],
        ['symbol' => 'META', 'name' => 'Meta Platforms', 'sector' => 'Technology'],
        ['symbol' => 'BRK-B', 'name' => 'Berkshire Hathaway', 'sector' => 'Financials'],
        ['symbol' => 'JPM', 'name' => 'JPMorgan Chase', 'sector' => 'Financials'],
        ['symbol' => 'V', 'name' => 'Visa Inc.', 'sector' => 'Financials'],
        ['symbol' => 'JNJ', 'name' => 'Johnson & Johnson', 'sector' => 'Healthcare'],
    ],

];
