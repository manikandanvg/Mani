<?php

/**
 * Ready replies for the Support Chat desk, and the rules of the auto-reply bot (2026-11-18).
 *
 * Each reply is FIXED TEXT: nothing about the member (name, ID, balance, phone) is ever put
 * into it, so a reply can never leak data. `match` is a pattern looked for in the user's own
 * message to suggest the reply (desk) or to pick the acknowledgement (bot).
 *
 * The bot only ACKNOWLEDGES: it posts one of these texts, once per chat, and changes nothing
 * else. It is OFF unless SUPPORT_BOT_AUTO_REPLY=true is set in .env.
 */
return [

    'bot' => [
        'auto_reply' => (bool) env('SUPPORT_BOT_AUTO_REPLY', false),
        'name' => 'Auto reply',
        // used when no topic matches
        'fallback' => 'general',
        // Follow-ups: the bot may answer a chat at most this many times in all, so a user can
        // never end up in a loop with it. After that only staff reply.
        'max_replies' => 3,
        // a follow-up that is only a thank-you / "ok" (no new question in it)
        'thanks' => '^(\W|ok|okay|okey|thanks?|thank\s*(you|u)|tq|ty|sir|madam|mam|team|fine|noted|super|good|great|welcome|நன்றி|சரி|ஓகே)+$',
    ],

    /*
     * Tamil versions of the same replies (2026-11-18), keyed like `templates`. Used by the bot when
     * the user wrote in Tamil script, and offered to the desk as "… — தமிழ்". A reply with no Tamil
     * version falls back to English. Same rule: fixed text, nothing about the member.
     */
    'tamil' => [
        'settlement' => "அன்புள்ள விநியோகஸ்தரே,\n\nஎங்களைத் தொடர்பு கொண்டதற்கு நன்றி. உங்கள் ஒப்பந்தத்தின் செட்டில்மென்ட் குறித்த கோரிக்கை பதிவு செய்யப்பட்டுள்ளது.\n\nஒப்பந்தம், அதன் செட்டில்மென்ட் தேதியன்று அல்லது அதற்குப் பிறகு தலைமை அலுவலகத்தால் செட்டில் செய்யப்படும்: அது ஒப்பந்தத்தின் முடிவு தேதி; தங்க சேமிப்புத் திட்டத்திற்கு முடிவு தேதியிலிருந்து ஒரு மாதம் கழித்து. இதற்கான கோரிக்கையை உங்கள் கிளை \"Settlements\" டிக்கெட்டாகப் பதிவு செய்யும்; பின்னர் செட்டில்மென்ட் ஒரு QR ஆக வழங்கப்படும். அதை ஒப்பந்தத்தின் கிளையிலோ தலைமை அலுவலகத்திலோ ரிடீம் செய்யலாம்.\n\nதேதி கடந்திருந்தால், டிக்கெட்டைப் பதிவு செய்யுமாறு உங்கள் கிளையிடம் கேட்கவும்; நிலையைச் சரிபார்க்க ஒப்பந்த எண்ணை இங்கே தெரிவிக்கவும்.\n\nலார்ட்ஸ் உதவி மையம்",

        'settlement_raise' => "அன்புள்ள டீலரே,\n\nசெட்டில்மென்ட், ஒப்பந்தத்தின் விநியோகஸ்தருக்காக \"Settlements\" வகையில் பதிவு செய்யப்படும் டிக்கெட்டிலிருந்து மட்டுமே கவனிக்கப்படும். ஒப்பந்தத்தின் செட்டில்மென்ட் தேதியன்று அல்லது அதற்குப் பிறகே சாஃப்ட்வேர் அதை ஏற்கும்; இன்னும் தேதி வரவில்லை என்றால் அந்தத் தேதியைக் காட்டும்.\n\nதயவுசெய்து \"Settlements\" வகையில், ஒப்பந்த எண்ணைத் தலைப்பில் குறிப்பிட்டு புதிய டிக்கெட்டைப் பதிவு செய்யவும். இந்த உரையாடலை முடிக்கிறோம்; அந்த டிக்கெட்டிலிருந்து செட்டில்மென்ட் கவனிக்கப்படும்.\n\nலார்ட்ஸ் உதவி மையம்",

        'settlement_progress' => "அன்புள்ள டீலரே,\n\nஇந்த செட்டில்மென்ட் கோரிக்கை கிடைத்தது. எங்கள் கணக்குப் பிரிவு ஒப்பந்தம், செலுத்திய தவணைகள் மற்றும் இறுதி மதிப்பைச் சரிபார்த்து வருகிறது; அதன் பிறகு செட்டில்மென்ட் வழங்கப்படும்.\n\nஇதே உரையாடலில் தெரிவிப்போம். ஒப்பந்தத்தையும் அதன் QR-ஐயும் பில்லிங் சாஃப்ட்வேரில் Support & Track → Track Distributor மற்றும் Track QR பகுதிகளில் பார்க்கலாம்.\n\nலார்ட்ஸ் உதவி மையம்",

        'settlement_not_due' => "அன்புள்ள டீலரே,\n\nஇந்த ஒப்பந்தத்தைச் சரிபார்த்தோம்; அதன் செட்டில்மென்ட் தேதி இன்னும் வரவில்லை. ஒப்பந்தம் அதன் முடிவு தேதியன்று அல்லது அதற்குப் பிறகும், தங்க சேமிப்புத் திட்டம் முடிவு தேதியிலிருந்து ஒரு மாதம் கழித்தும் செட்டில் செய்யப்படும்.\n\nதயவுசெய்து அந்தத் தேதியன்று அல்லது அதற்குப் பிறகு செட்டில்மென்ட் டிக்கெட்டைப் பதிவு செய்யவும். இந்த உரையாடலை முடிக்கிறோம்.\n\nலார்ட்ஸ் உதவி மையம்",

        'settlement_done' => "அன்புள்ள விநியோகஸ்தரே,\n\nஉங்கள் ஒப்பந்தம் செட்டில் செய்யப்பட்டு, செட்டில்மென்ட் ஒரு QR ஆக வழங்கப்பட்டுள்ளது. அது செயலியில் காட்டப்படும்; ஒப்பந்தத்தின் கிளையிலோ தலைமை அலுவலகத்திலோ அதை ரிடீம் செய்யலாம்.\n\nஇந்த உரையாடலை முடிக்கிறோம்; எப்போது வேண்டுமானாலும் மீண்டும் எங்களுக்கு எழுதலாம்.\n\nலார்ட்ஸ் உதவி மையம்",
        'sales_return' => "அன்புள்ள விநியோகஸ்தரே,\n\nஎங்களைத் தொடர்பு கொண்டதற்கு நன்றி. உங்கள் சேல்ஸ் ரிட்டர்ன் குறித்த கோரிக்கை பதிவு செய்யப்பட்டுள்ளது.\n\nதலைமை அலுவலக ஒப்புதலுக்குப் பிறகே சேல்ஸ் ரிட்டர்ன் தொகை வழங்கப்படும்; காயின்கள் திருப்பித் தரப்பட்டிருந்தால், அவை கிளைக்கு வந்து சரிபார்க்கப்பட்ட பிறகு வழங்கப்படும். உங்கள் கோரிக்கையைச் சரிபார்த்து இதே உரையாடலில் தெரிவிப்போம்.\n\nசேல்ஸ் ரிட்டர்ன் எண் அல்லது பில் எண் மற்றும் தேதியைத் தயவுசெய்து தெரிவிக்கவும்.\n\nலார்ட்ஸ் உதவி மையம்",

        'old_system' => "அன்புள்ள விநியோகஸ்தரே,\n\nஎங்களைத் தொடர்பு கொண்டதற்கு நன்றி. பழைய சாஃப்ட்வேரில் இருந்த இருப்பு குறித்த உங்கள் கோரிக்கை பதிவு செய்யப்பட்டுள்ளது.\n\nபழைய சாஃப்ட்வேரின் இருப்புகள், எங்கள் கணக்குப் பிரிவு பழைய பதிவுகளுடன் சரிபார்த்த பிறகே புதிய சாஃப்ட்வேரில் சேர்க்கப்படும். உங்கள் கோரிக்கையைச் சரிபார்த்து இதே உரையாடலில் தெரிவிப்போம்.\n\nஎது விடுபட்டுள்ளது (கேஷ் வாலட், டிஜி கோல்டு அல்லது ஸ்டாக்), அதன் தொகை அல்லது எடை, எந்த மாதத்திற்கு உரியது என்பதைத் தயவுசெய்து தெரிவிக்கவும்.\n\nலார்ட்ஸ் உதவி மையம்",

        'use_form' => "அன்புள்ள டீலரே,\n\nமொபைல் எண் மாற்றம், பெயர் மாற்றம் அல்லது ஐடியை வேறு நபருக்கு மாற்றுதல் ஆகியவை அதற்கான கோரிக்கைப் படிவத்தின் மூலம் மட்டுமே ஏற்கப்படும்.\n\nதயவுசெய்து புதிய டிக்கெட்டைப் பதிவு செய்து, Mobile Number Change, Name Change / Correction அல்லது Switch Account to Another Person என்ற வகையைத் தேர்ந்தெடுக்கவும். படிவத்தை நிரப்பி, கீழ்க்கண்டவற்றை இணைக்கவும்:\n• விநியோகஸ்தரும் டீலரும் கையொப்பமிட்ட கோரிக்கைக் கடிதம்\n• ஆதார் அட்டை\n• பான் அட்டை\n\nஇந்த உரையாடலை முடிக்கிறோம்; புதிய டிக்கெட்டிலிருந்து கோரிக்கை கவனிக்கப்படும்.\n\nலார்ட்ஸ் உதவி மையம்",

        'change_refused' => "அன்புள்ள டீலரே,\n\nஇந்தக் கோரிக்கையைச் சரிபார்த்தோம்; மாற்றத்தைச் செய்ய இயலவில்லை: ஆவணங்களில் உள்ள விவரங்கள் கோரிக்கையுடன் பொருந்தவில்லை.\n\nஇதற்கு மாறாகக் காட்டும் ஆவணம் உங்களிடம் இருந்தால், அதனுடன் கோரிக்கையை மீண்டும் பதிவு செய்யவும்.\n\nலார்ட்ஸ் உதவி மையம்",

        'guide_earning' => "அன்புள்ள டீலரே,\n\nஇதை நீங்களே பில்லிங் சாஃப்ட்வேரில் பார்க்கலாம்: Support & Track → Track Earning.\n\nவிநியோகஸ்தர் ஐடி (அல்லது மொபைல் எண்) உள்ளிடவும். ஒவ்வொரு சேல்ஸ் இன்சென்டிவ், பில் மார்ஜின் மற்றும் கூப்பன் ஆகியவை அவற்றின் தேதியுடனும், நிலுவையில் உள்ளதா, ஒப்புதல் பெற்றதா அல்லது வழங்கப்பட்டதா என்ற நிலையுடனும், அந்த விநியோகஸ்தரின் வாலட் பதிவுகளுடனும் அங்கே காட்டப்படும்.\n\nஅங்கே ஏதேனும் பதிவு இல்லை அல்லது தவறாக இருந்தால், பில் எண் மற்றும் தேதியுடன் இதே உரையாடலில் பதிலளிக்கவும்; அந்தப் பதிவைச் சரிபார்க்கிறோம்.\n\nலார்ட்ஸ் உதவி மையம்",

        'guide_distributor' => "அன்புள்ள டீலரே,\n\nஇதை நீங்களே பில்லிங் சாஃப்ட்வேரில் பார்க்கலாம்: Support & Track → Track Distributor.\n\nவிநியோகஸ்தர் ஐடி, மொபைல் எண் அல்லது பெயரை உள்ளிடவும். பதிவில் உள்ள சுயவிவரம், பில்கள் மற்றும் ஒப்பந்தங்கள், தங்க சேமிப்புத் தவணைகள், வாலட் மற்றும் அந்த விநியோகஸ்தரின் டிக்கெட்டுகள் அங்கே காட்டப்படும்.\n\nஅங்கே ஏதேனும் தவறாக இருந்தால், எது தவறு, அது எப்படி இருக்க வேண்டும் என்பதை இதே உரையாடலில் தெரிவிக்கவும்.\n\nலார்ட்ஸ் உதவி மையம்",

        'guide_qr' => "அன்புள்ள டீலரே,\n\nஇதை நீங்களே பில்லிங் சாஃப்ட்வேரில் பார்க்கலாம்: Support & Track → Track QR.\n\nQR குறியீடு, பில் எண், ஒப்பந்த எண் அல்லது விநியோகஸ்தர் ஐடியை உள்ளிடவும். ஒவ்வொரு QR-ம் அதன் மதிப்புடனும், நிலுவையில் உள்ளதா, ரிடீம் செய்யப்பட்டதா, ரத்து செய்யப்பட்டதா அல்லது தலைமை அலுவலக ஒப்புதலுக்காகக் காத்திருக்கிறதா என்ற நிலையுடனும், எங்கே எப்போது ரிடீம் செய்யப்பட்டது என்பதுடனும் அங்கே காட்டப்படும்.\n\nஅங்கே ஒரு QR இல்லை அல்லது அதன் நிலை தவறாக இருந்தால், QR குறியீடு அல்லது பில் எண்ணுடன் இதே உரையாடலில் பதிலளிக்கவும்.\n\nலார்ட்ஸ் உதவி மையம்",

        'guide_stock' => "அன்புள்ள டீலரே,\n\nஇதை நீங்களே பில்லிங் சாஃப்ட்வேரில் பார்க்கலாம்: Support & Track → Track Stock.\n\nஉங்கள் கிளையின் தங்கம், வெள்ளி மற்றும் கேஷ் ஸ்டாக்கின் ஒவ்வொரு நகர்வும் — பில்கள், ரிடீம்கள், ஒப்புதல் பெற்ற ஆர்டர்கள், ரிட்டர்ன்கள் — பதிவு செய்யப்பட்ட வரிசையில், ஒவ்வொன்றுக்கும் பிறகான இருப்புடன் அங்கே காட்டப்படும்.\n\nஅங்கே ஏதேனும் பதிவு இல்லை அல்லது தவறாக இருந்தால், அதன் தேதி மற்றும் பில் / ஆர்டர் எண்ணுடன் இதே உரையாடலில் பதிலளிக்கவும்.\n\nலார்ட்ஸ் உதவி மையம்",
        'phone_change' => "அன்புள்ள விநியோகஸ்தரே,\n\nஎங்களைத் தொடர்பு கொண்டதற்கு நன்றி. உங்கள் மொபைல் எண் மாற்றக் கோரிக்கை பதிவு செய்யப்பட்டுள்ளது.\n\nஉங்கள் பாதுகாப்பிற்காக, மொபைல் எண் மாற்றம் உங்கள் கிளை மூலம் அனுப்பப்படும் கோரிக்கையின் பேரில் மட்டுமே செய்யப்படும். தயவுசெய்து கீழ்க்கண்டவற்றுடன் உங்கள் கிளைக்குச் செல்லவும்:\n• நீங்களும் டீலரும் கையொப்பமிட்ட கோரிக்கைக் கடிதம்\n• ஆதார் அட்டை\n• பான் அட்டை\n\nகிளை இந்த ஆவணங்களுடன் \"Mobile Number Change\" டிக்கெட்டைப் பதிவு செய்யும்; தலைமை அலுவலகம் சரிபார்த்த பிறகு மாற்றம் செய்யப்படும். அடையாள எண்களை இந்த உரையாடலில் அனுப்ப வேண்டாம்.\n\nலார்ட்ஸ் உதவி மையம்",

        'name_change' => "அன்புள்ள விநியோகஸ்தரே,\n\nஎங்களைத் தொடர்பு கொண்டதற்கு நன்றி. உங்கள் பெயர் மாற்ற / திருத்தக் கோரிக்கை பதிவு செய்யப்பட்டுள்ளது.\n\nஉங்கள் பாதுகாப்பிற்காக, பெயர் மாற்றம் உங்கள் கிளை மூலம் அனுப்பப்படும் கோரிக்கையின் பேரில் மட்டுமே செய்யப்படும். தயவுசெய்து கீழ்க்கண்டவற்றுடன் உங்கள் கிளைக்குச் செல்லவும்:\n• நீங்களும் டீலரும் கையொப்பமிட்ட கோரிக்கைக் கடிதம்\n• ஆதார் அட்டை\n• பான் அட்டை\n\nகிளை இந்த ஆவணங்களுடன் \"Name Change / Correction\" டிக்கெட்டைப் பதிவு செய்யும்; தலைமை அலுவலகம் சரிபார்த்த பிறகு மாற்றம் செய்யப்படும். அடையாள எண்களை இந்த உரையாடலில் அனுப்ப வேண்டாம்.\n\nலார்ட்ஸ் உதவி மையம்",

        'account_transfer' => "அன்புள்ள விநியோகஸ்தரே,\n\nஎங்களைத் தொடர்பு கொண்டதற்கு நன்றி. உங்கள் ஐடியை வேறு நபருக்கு மாற்றும் கோரிக்கை பதிவு செய்யப்பட்டுள்ளது.\n\nஐடி மாற்றம் உங்கள் கிளை மூலம் அனுப்பப்படும் கோரிக்கையின் பேரில் மட்டுமே செய்யப்படும். தயவுசெய்து கீழ்க்கண்டவற்றுடன் உங்கள் கிளைக்குச் செல்லவும்:\n• நீங்களும் (தற்போதைய உரிமையாளர்) டீலரும் கையொப்பமிட்ட கோரிக்கைக் கடிதம்\n• புதிய நபரின் ஆதார் அட்டை\n• புதிய நபரின் பான் அட்டை\n\nகிளை இந்த ஆவணங்களுடன் \"Switch Account to Another Person\" டிக்கெட்டைப் பதிவு செய்யும்; தலைமை அலுவலகம் சரிபார்த்த பிறகு மாற்றம் செய்யப்படும். அடையாள எண்களை இந்த உரையாடலில் அனுப்ப வேண்டாம்.\n\nலார்ட்ஸ் உதவி மையம்",

        'change_done' => "அன்புள்ள விநியோகஸ்தரே,\n\nஉங்கள் ஆவணங்களைச் சரிபார்த்த பிறகு, நீங்கள் கோரிய மாற்றம் உங்கள் பதிவில் செய்யப்பட்டுள்ளது.\n\nமொபைல் எண் மாற்றப்பட்டிருந்தால், தயவுசெய்து புதிய எண்ணுடன் செயலியில் மீண்டும் உள்நுழையவும்.\n\nஇந்த உரையாடலை முடிக்கிறோம்; எப்போது வேண்டுமானாலும் மீண்டும் எங்களுக்கு எழுதலாம்.\n\nலார்ட்ஸ் உதவி மையம்",

        'docs_missing' => "அன்புள்ள டீலரே,\n\nஇந்த மாற்றத்தை இப்போது செய்ய இயலவில்லை: ஒரு ஆவணம் இல்லை அல்லது தெளிவாக இல்லை. மாற்றக் கோரிக்கைக்கு மூன்றும் தேவை:\n• விநியோகஸ்தரும் டீலரும் இருவரும் கையொப்பமிட்ட கோரிக்கைக் கடிதம்\n• ஆதார் அட்டை\n• பான் அட்டை\n\nவிடுபட்ட ஆவணத்தை இங்கே இணைத்து இதே உரையாடலில் பதிலளிக்கவும். அதுவரை கோரிக்கை திறந்தே இருக்கும்.\n\nலார்ட்ஸ் உதவி மையம்",
        'wallet' => "அன்புள்ள விநியோகஸ்தரே,\n\nஎங்களைத் தொடர்பு கொண்டதற்கு நன்றி. உங்கள் வாலட் / டிஜி கோல்டு இருப்பு குறித்த கோரிக்கை பதிவு செய்யப்பட்டுள்ளது.\n\nஎங்கள் கணக்குப் பிரிவு உங்கள் இருப்பைப் பதிவுகளுடன் சரிபார்த்து வருகிறது. சரிபார்ப்பு முடிந்ததும் இதே உரையாடலில் தெரிவிப்போம்.\n\nவிரைவாகச் சரிபார்க்க, தயவுசெய்து கீழ்க்கண்டவற்றைத் தெரிவிக்கவும்:\n• நீங்கள் எதிர்பார்க்கும் தொகை\n• அது எந்த மாதம் அல்லது தேதிக்கு உரியது\n\nஉங்கள் கடவுச்சொல் அல்லது OTP-ஐ யாரிடமும் பகிர வேண்டாம்.\n\nலார்ட்ஸ் உதவி மையம்",

        'withdrawal' => "அன்புள்ள விநியோகஸ்தரே,\n\nஎங்களைத் தொடர்பு கொண்டதற்கு நன்றி. உங்கள் பணம் எடுத்தல் (Withdrawal) குறித்த கோரிக்கை பதிவு செய்யப்பட்டுள்ளது.\n\nதலைமை அலுவலக ஒப்புதலுக்குப் பிறகு, உங்கள் கிளை மூலம் பணம் வழங்கப்படும். உங்கள் கோரிக்கையின் நிலையைச் சரிபார்த்து இதே உரையாடலில் தெரிவிப்போம்.\n\nகோரிக்கை செய்த தேதி மற்றும் தொகையை இதுவரை குறிப்பிடவில்லை என்றால், தயவுசெய்து தெரிவிக்கவும்.\n\nலார்ட்ஸ் உதவி மையம்",

        'incentive' => "அன்புள்ள விநியோகஸ்தரே,\n\nஎங்களைத் தொடர்பு கொண்டதற்கு நன்றி. உங்கள் ஊக்கத்தொகை குறித்த கோரிக்கை பதிவு செய்யப்பட்டுள்ளது.\n\nதலைமை அலுவலக ஒப்புதலுக்குப் பிறகே ஊக்கத்தொகை வாலட்டில் வரவு வைக்கப்படும். ஒரு நாளில் பெறக்கூடிய வருமானம், My Status பகுதியில் காட்டப்படும் உங்கள் Earning Potential (EP) அளவிற்குள் இருக்கும். உங்கள் கோரிக்கையைச் சரிபார்த்து இதே உரையாடலில் தெரிவிப்போம்.\n\nஎந்த மாதம், முடிந்தால் எந்த பில் அல்லது எந்த விநியோகஸ்தர் தொடர்பானது என்பதைத் தெரிவிக்கவும்.\n\nலார்ட்ஸ் உதவி மையம்",

        'gold_saving' => "அன்புள்ள விநியோகஸ்தரே,\n\nஎங்களைத் தொடர்பு கொண்டதற்கு நன்றி. உங்கள் தங்க சேமிப்புத் திட்டம் குறித்த கோரிக்கை பதிவு செய்யப்பட்டுள்ளது.\n\nஉங்கள் தவணைகளை வசூல் பதிவுகளுடன் சரிபார்த்து இதே உரையாடலில் தெரிவிப்போம்.\n\nதவணை செலுத்திய தேதி மற்றும் கிளையைத் தயவுசெய்து தெரிவிக்கவும்.\n\nலார்ட்ஸ் உதவி மையம்",

        'redeem' => "அன்புள்ள விநியோகஸ்தரே,\n\nஎங்களைத் தொடர்பு கொண்டதற்கு நன்றி. உங்கள் QR / ரிடீம் குறித்த கோரிக்கை பதிவு செய்யப்பட்டுள்ளது.\n\nQR-ஐ, கிளையில் இருப்பில் உள்ள தங்கம் அல்லது வெள்ளிப் பொருட்களுக்கு ரிடீம் செய்யலாம். உங்கள் கோரிக்கையைச் சரிபார்த்து இதே உரையாடலில் தெரிவிப்போம்.\n\nபில் எண் மற்றும் நீங்கள் சென்ற கிளையைத் தயவுசெய்து தெரிவிக்கவும்.\n\nலார்ட்ஸ் உதவி மையம்",

        'documents' => "அன்புள்ள விநியோகஸ்தரே,\n\nஎங்களைத் தொடர்பு கொண்டதற்கு நன்றி. உங்கள் ஒப்பந்தம் / இன்வாய்ஸ் குறித்த கோரிக்கை பதிவு செய்யப்பட்டுள்ளது.\n\nஉங்கள் ஒப்பந்தங்கள் மற்றும் வரி இன்வாய்ஸ்கள் செயலியில் Documents பகுதியில் உள்ளன. ஏதேனும் ஆவணம் இல்லை என்றாலோ, விவரம் தவறாக இருந்தாலோ, பில் எண்ணையும் திருத்த வேண்டிய விவரத்தையும் தெரிவிக்கவும்; நாங்கள் சரிபார்க்கிறோம்.\n\nலார்ட்ஸ் உதவி மையம்",

        'dealer' => "அன்புள்ள டீலரே,\n\nஎங்களைத் தொடர்பு கொண்டதற்கு நன்றி. உங்கள் ஸ்டாக் / ஆர்டர் குறித்த கோரிக்கை பதிவு செய்யப்பட்டுள்ளது.\n\nதலைமை அலுவலக ஒப்புதலுக்குப் பிறகு ஆர்டர்கள் வழங்கப்படும். உங்கள் கோரிக்கையைச் சரிபார்த்து இதே உரையாடலில் தெரிவிப்போம்.\n\nஆர்டர் எண் மற்றும் ஆர்டர் செய்த தேதியைத் தயவுசெய்து தெரிவிக்கவும்.\n\nலார்ட்ஸ் உதவி மையம்",

        'status' => "அன்புள்ள விநியோகஸ்தரே,\n\nஎங்களைத் தொடர்பு கொண்டதற்கு நன்றி. உங்கள் வணிக மதிப்பு / நிலை குறித்த கோரிக்கை பதிவு செய்யப்பட்டுள்ளது.\n\nஉங்கள் வணிக மதிப்பு, குழு வணிக மதிப்பு மற்றும் நிலை ஆகியவை செயலியில் My Status பகுதியில் காட்டப்படும்; அவை ஒவ்வொரு இரவும் புதுப்பிக்கப்படும். உங்கள் கோரிக்கையைச் சரிபார்த்து இதே உரையாடலில் தெரிவிப்போம்.\n\nலார்ட்ஸ் உதவி மையம்",

        'profile' => "அன்புள்ள விநியோகஸ்தரே,\n\nஎங்களைத் தொடர்பு கொண்டதற்கு நன்றி. உங்கள் சுயவிவர மாற்றம் குறித்த கோரிக்கை பதிவு செய்யப்பட்டுள்ளது.\n\nஉங்கள் பாதுகாப்பிற்காக, பெயர், மொபைல் எண் அல்லது வங்கி விவர மாற்றம், உங்கள் கிளையில் அடையாளச் சான்றுடன் சரிபார்த்த பிறகே செய்யப்படும். தயவுசெய்து உங்கள் கிளைக்குச் செல்லவும், அல்லது எந்த விவரம் மாற வேண்டும் என்பதை இங்கே தெரிவிக்கவும் (அடையாள எண்களை இந்த உரையாடலில் அனுப்ப வேண்டாம்).\n\nலார்ட்ஸ் உதவி மையம்",

        'team' => "அன்புள்ள விநியோகஸ்தரே,\n\nஎங்களைத் தொடர்பு கொண்டதற்கு நன்றி. உங்கள் குழு / இணைப்பு குறித்த கோரிக்கை பதிவு செய்யப்பட்டுள்ளது.\n\nசேர்க்கைப் பதிவுகளுடன் சரிபார்த்து இதே உரையாடலில் தெரிவிப்போம்.\n\nதொடர்புடைய விநியோகஸ்தர் ஐடி மற்றும் சேர்ந்த தேதியைத் தயவுசெய்து தெரிவிக்கவும்.\n\nலார்ட்ஸ் உதவி மையம்",

        'login' => "அன்புள்ள விநியோகஸ்தரே,\n\nஎங்களைத் தொடர்பு கொண்டதற்கு நன்றி. உள்நுழைவதில் உங்களுக்குச் சிரமம் இருப்பதைப் பதிவு செய்துள்ளோம்.\n\nபதிவு செய்த மொபைல் எண்ணிலிருந்து வரும் மிஸ்டு கால் மூலம் செயலி உங்கள் எண்ணைச் சரிபார்க்கிறது. பதிவு செய்த எண்ணின் சிம் அதே போனில் இருப்பதை உறுதி செய்து மீண்டும் முயற்சிக்கவும். அப்போதும் முடியவில்லை என்றால், திரையில் காட்டப்படும் செய்தியைத் தெரிவிக்கவும்.\n\nஉங்கள் கடவுச்சொல்லை யாரிடமும் பகிர வேண்டாம்.\n\nலார்ட்ஸ் உதவி மையம்",

        'app' => "அன்புள்ள விநியோகஸ்தரே,\n\nஎங்களைத் தொடர்பு கொண்டதற்கு நன்றி. ஏற்பட்ட சிரமத்திற்கு வருந்துகிறோம்.\n\nதயவுசெய்து செயலியைப் புதிய பதிப்பிற்கு அப்டேட் செய்து மீண்டும் முயற்சிக்கவும். பிரச்சனை தொடர்ந்தால், எந்தத் திரையில் ஏற்படுகிறது என்பதையும் காட்டப்படும் செய்தியையும் தெரிவிக்கவும்; எங்கள் குழு சரிபார்க்கும்.\n\nலார்ட்ஸ் உதவி மையம்",

        'general' => "அன்புள்ள விநியோகஸ்தரே,\n\nஎங்களைத் தொடர்பு கொண்டதற்கு நன்றி. உங்கள் செய்தி கிடைத்தது; எங்கள் குழு அதைச் சரிபார்த்து வருகிறது. இதே உரையாடலில் உங்களுக்குத் தெரிவிப்போம்.\n\nஉங்கள் கடவுச்சொல் அல்லது OTP-ஐ யாரிடமும் பகிர வேண்டாம்.\n\nலார்ட்ஸ் உதவி மையம்",

        'received' => "நன்றி. உங்கள் விவரங்கள் கிடைத்தன; அவை உங்கள் கோரிக்கையுடன் சேர்க்கப்பட்டுள்ளன. எங்கள் குழு சரிபார்த்து இதே உரையாடலில் தெரிவிக்கும்.\n\nலார்ட்ஸ் உதவி மையம்",

        'thanks' => "நன்றி. இதே உரையாடலில் உங்களுக்குத் தெரிவிப்போம். எப்போது வேண்டுமானாலும் இங்கே எங்களுக்கு எழுதலாம்.\n\nலார்ட்ஸ் உதவி மையம்",

        'need_details' => "அன்புள்ள விநியோகஸ்தரே,\n\nஇதைச் சரிபார்க்க எங்களுக்குக் கூடுதல் விவரங்கள் தேவை. தயவுசெய்து கீழ்க்கண்டவற்றைத் தெரிவிக்கவும்:\n• பில் எண் அல்லது தேதி\n• தொகை\n• தொடர்புடைய கிளை\n\nலார்ட்ஸ் உதவி மையம்",

        'under_review' => "அன்புள்ள விநியோகஸ்தரே,\n\nஉங்கள் கோரிக்கை எங்கள் கணக்குப் பிரிவின் சரிபார்ப்பில் உள்ளது. அது முடிந்தவுடன் இதே உரையாடலில் தெரிவிப்போம். உங்கள் பொறுமைக்கு நன்றி.\n\nலார்ட்ஸ் உதவி மையம்",

        'resolved' => "அன்புள்ள விநியோகஸ்தரே,\n\nஉங்கள் கோரிக்கை சரிபார்க்கப்பட்டு தீர்வு காணப்பட்டுள்ளது. தயவுசெய்து செயலியில் பார்க்கவும். இந்த உரையாடலை முடிக்கிறோம்; எப்போது வேண்டுமானாலும் மீண்டும் எங்களுக்கு எழுதலாம்.\n\nநன்றி,\nலார்ட்ஸ் உதவி மையம்",

        'no_change' => "அன்புள்ள விநியோகஸ்தரே,\n\nஉங்கள் கோரிக்கையைப் பதிவுகளுடன் சரிபார்த்தோம். செயலியில் காட்டப்படும் தொகை, திட்டத்தின்படி சரியானதே. இதற்கு மாறாகக் காட்டும் பில் அல்லது ரசீது உங்களிடம் இருந்தால், அதன் எண் மற்றும் தேதியைத் தெரிவிக்கவும்; மீண்டும் சரிபார்க்கிறோம்.\n\nலார்ட்ஸ் உதவி மையம்",
    ],

    // Which topic wins when a message fits several: the specific ones first, the broad
    // "wallet / amount missing" near the end.
    'priority' => ['account_transfer', 'phone_change', 'name_change', 'sales_return', 'old_system', 'settlement', 'withdrawal', 'incentive', 'gold_saving', 'redeem', 'documents', 'status', 'profile', 'team', 'login', 'dealer', 'wallet', 'app'],

    'templates' => [

        // ---- change requests (user 2026-12-23): taken only on a branch ticket, with the three documents ----

        'phone_change' => [
            'title' => 'Mobile number change — how to request',
            'match' => '(mobile|phone|cell)\s*(no\b|no\.|num\w*)\D{0,25}(chang|correct|updat|wrong)|(chang\w*|correct\w*|updat\w*)\D{0,25}(mobile|phone|cell)\s*(no\b|no\.|num\w*)|மொபைல் எண்|போன் நம்பர்',
            'bot' => true,
            'body' => "Dear Distributor,\n\nThank you for writing to us. We have noted your request to change your mobile number.\n\nFor your safety, a mobile number is changed only on a request raised by your branch. Please visit your branch with:\n• a request letter signed by you and by the dealer,\n• your Aadhaar card, and\n• your PAN card.\n\nThe branch raises a \"Mobile Number Change\" ticket with these documents, and Head Office makes the change after checking them. Please do not send ID numbers in this chat.\n\nLord's Support Desk",
        ],

        'name_change' => [
            'title' => 'Name change / correction — how to request',
            'match' => 'name.{0,20}(chang|correct|spell|mistake)|(chang|correct)\w*.{0,20}\bname\b|spelling|பெயர் மாற்ற',
            'bot' => true,
            'body' => "Dear Distributor,\n\nThank you for writing to us. We have noted your request to change / correct the name on your ID.\n\nFor your safety, a name is changed only on a request raised by your branch. Please visit your branch with:\n• a request letter signed by you and by the dealer,\n• your Aadhaar card, and\n• your PAN card.\n\nThe branch raises a \"Name Change / Correction\" ticket with these documents, and Head Office makes the change after checking them. Please do not send ID numbers in this chat.\n\nLord's Support Desk",
        ],

        'account_transfer' => [
            'title' => 'Switch the account to another person — how to request',
            'match' => 'id to (a )?new person|to (a )?new person|switch(ing)? (the |my )?(account|id)|transfer (of )?(the |my )?(id|account)|(account|id) (holder|owner)',
            'bot' => true,
            'body' => "Dear Distributor,\n\nThank you for writing to us. We have noted your request to switch your ID to another person.\n\nAn ID is switched only on a request raised by your branch. Please visit your branch with:\n• a request letter signed by you (the present holder) and by the dealer,\n• the Aadhaar card of the new person, and\n• the PAN card of the new person.\n\nThe branch raises a \"Switch Account to Another Person\" ticket with these documents, and Head Office makes the change after checking them. Please do not send ID numbers in this chat.\n\nLord's Support Desk",
        ],

        'sales_return' => [
            'title' => 'Sales return — status',
            'match' => 'sales? returns?|return sales|\bSR-\d',
            'bot' => true,
            'body' => "Dear Distributor,\n\nThank you for writing to us. We have noted your query about a sales return.\n\nA sales return is paid after Head Office has approved it; for a return of coins, after the coins have reached the branch and been checked. We are checking your case and will update you in this chat.\n\nPlease reply with the sales return number (SR-…) or the bill number, and the date.\n\nLord's Support Desk",
        ],

        // ---- settlements (user 2026-12-23) ----

        'settlement' => [
            'title' => 'Settlement / contract matured — how it is settled',
            'match' => 'settl|settalment|matur|(contract|scheme|plan|\\bg ?\\d{1,2}\\b).{0,25}(expir|completed|ended)|(expir\\w*|completed).{0,25}(contract|scheme|plan|\\bg ?\\d{1,2}\\b)|closing amount|செட்டில்|முதிர்வு',
            'bot' => true,
            'body' => "Dear Distributor,\n\nThank you for writing to us. We have noted your query about the settlement of your contract.\n\nA contract is settled by Head Office on or after its settlement date: the end date of the contract, and for a Gold Saving plan one month after the end date. The request is raised by your branch as a \"Settlements\" ticket, and the settlement is then issued as a QR that is redeemed at the branch of the contract or at Head Office.\n\nPlease ask your branch to raise the ticket if the date has passed, and reply here with the contract number so that we can check its status.\n\nLord's Support Desk",
        ],

        'settlement_raise' => [
            'title' => 'Desk: settlement — raise it as a Settlements ticket',
            'match' => null,
            'bot' => false,
            'body' => "Dear Dealer,\n\nA settlement is taken up only from a ticket of the category \"Settlements\", raised for the distributor of the contract. The software accepts it on or after the settlement date of the contract, and tells you the date when it is not yet due.\n\nPlease raise a new ticket under \"Settlements\" with the contract number in the subject. We are closing this chat; the settlement will be taken up from that ticket.\n\nLord's Support Desk",
        ],

        'settlement_progress' => [
            'title' => 'Desk: settlement — received, under process',
            'match' => null,
            'bot' => false,
            'body' => "Dear Dealer,\n\nWe have received this settlement request. Our accounts team is checking the contract, the instalments paid and the closing value, and the settlement will be issued after that check.\n\nWe will update you in this chat. You can follow the contract and its QR in the billing software under Support & Track → Track Distributor and Track QR.\n\nLord's Support Desk",
        ],

        'settlement_not_due' => [
            'title' => 'Desk: settlement — not yet due',
            'match' => null,
            'bot' => false,
            'body' => "Dear Dealer,\n\nWe have checked this contract and it has not reached its settlement date. A contract is settled on or after its end date, and a Gold Saving plan one month after its end date.\n\nPlease raise the settlement ticket on or after that date. We are closing this chat.\n\nLord's Support Desk",
        ],

        'settlement_done' => [
            'title' => 'Desk: settlement — issued',
            'match' => null,
            'bot' => false,
            'body' => "Dear Distributor,\n\nYour contract has been settled and the settlement has been issued as a QR. It is shown in the app, and it is redeemed at the branch of the contract or at Head Office.\n\nWe are closing this chat; you can write to us again at any time.\n\nLord's Support Desk",
        ],

        'old_system' => [
            'title' => 'Old software balance / Digi Gold / stock',
            'match' => '\bold\s+(app|software|billing|digi|wallet)|not credited\s+to new|transfer to new app',
            'bot' => true,
            'body' => "Dear Distributor,\n\nThank you for writing to us. We have noted your query about a balance of the old software.\n\nBalances of the old software are brought into the new one after our accounts team has verified them against the old records. We are checking your case and will update you in this chat.\n\nPlease reply with what is missing (cash wallet, Digi Gold or stock), the amount or weight, and the month it relates to.\n\nLord's Support Desk",
        ],

        'wallet' => [
            'title' => 'Wallet / Digi Gold balance or amount missing',
            'match' => 'wallet|digi|balance|missing|migrat|not credit|credited|not received|amount|வாலட்|பணம்|தொகை|வரவில்லை',
            'bot' => true,
            'body' => "Dear Distributor,\n\nThank you for writing to us. We have noted your query about your wallet / Digi Gold balance.\n\nOur accounts team is checking your balance against the records, and we will update you in this chat once it is verified.\n\nTo help us check faster, please reply with:\n• the amount you expect, and\n• the month or date it relates to.\n\nPlease do not share your password or any OTP with anyone.\n\nLord's Support Desk",
        ],

        'withdrawal' => [
            'title' => 'Withdrawal / payout request',
            'match' => 'withdraw|payout|\bbank\b|\bupi\b',
            'bot' => true,
            'body' => "Dear Distributor,\n\nThank you for writing to us. We have noted your query about your withdrawal.\n\nWithdrawals are paid out through your branch after Head Office approval. We are checking the status of your request and will update you in this chat.\n\nPlease reply with the date and the amount of the request if you have not mentioned them.\n\nLord's Support Desk",
        ],

        'incentive' => [
            'title' => 'Incentive / commission / CBC / billing margin',
            'match' => 'incentive|commission|\bic\b|cbc|coupon|margin|income|salary|கமிஷன்|ஊக்கத்தொகை',
            'bot' => true,
            'body' => "Dear Distributor,\n\nThank you for writing to us. We have noted your query about your incentive.\n\nIncentives are credited to the wallet only after Head Office approval, and the earning for a day is limited by your Earning Potential (EP) shown under My Status. We are checking your case and will update you in this chat.\n\nPlease reply with the month and, if possible, the bill or distributor it relates to.\n\nLord's Support Desk",
        ],

        'gold_saving' => [
            'title' => 'Gold Saving renewal / instalment',
            'match' => 'renew|instal|saving|monthly|\bdue\b|சேமிப்பு|தவணை',
            'bot' => true,
            'body' => "Dear Distributor,\n\nThank you for writing to us. We have noted your query about your Gold Saving plan.\n\nWe are checking your instalments against the collection records and will update you in this chat.\n\nPlease reply with the date and the branch where the instalment was paid.\n\nLord's Support Desk",
        ],

        'redeem' => [
            'title' => 'QR / redemption / gold or silver delivery',
            'match' => '\bqr\b|redeem|redemption|coin|deliver|தங்கம்|காயின்',
            'bot' => true,
            'body' => "Dear Distributor,\n\nThank you for writing to us. We have noted your query about your QR / redemption.\n\nA QR is redeemed for gold or silver items at the branch, against the stock held there. We are checking your case and will update you in this chat.\n\nPlease reply with the bill number and the branch you visited.\n\nLord's Support Desk",
        ],

        'documents' => [
            'title' => 'Contract / invoice / bill copy',
            'match' => 'contract|invoice|\bbill\b|pdf|receipt|ஒப்பந்த|பில்|ரசீது',
            'bot' => true,
            'body' => "Dear Distributor,\n\nThank you for writing to us. We have noted your query about your contract / invoice.\n\nYour contracts and tax invoices are available in the app under Documents. If a document is missing or shows a wrong detail, please reply with the bill number and what needs correction, and we will check it.\n\nLord's Support Desk",
        ],

        'dealer' => [
            'title' => 'Dealer: stock / order / branch',
            'match' => '\bstock|\border|dealership|supply|ஸ்டாக்|ஆர்டர்',
            'bot' => true,
            'body' => "Dear Dealer,\n\nThank you for writing to us. We have noted your query about your stock / order.\n\nOrders are supplied after Head Office approval. We are checking your case and will update you in this chat.\n\nPlease reply with the order number and the date it was raised.\n\nLord's Support Desk",
        ],

        'status' => [
            'title' => 'BV / rank / promotion / EP',
            'match' => '\bbv\b|gbv|rank|promotion|\bep\b|earning potential|stage|business value',
            'bot' => true,
            'body' => "Dear Distributor,\n\nThank you for writing to us. We have noted your query about your business value / stage.\n\nYour business value, group business value and stage are shown in the app under My Status, and are refreshed every night. We are checking your case and will update you in this chat.\n\nLord's Support Desk",
        ],

        'profile' => [
            'title' => 'Profile / KYC / mobile or name change',
            'match' => 'kyc|aadhaa?r|\bpan\b|profile|nominee|name change|mobile number|phone number|address|change my|update my|மாற்ற',
            'bot' => true,
            'body' => "Dear Distributor,\n\nThank you for writing to us. We have noted your request about your profile details.\n\nFor your safety, a change of name, mobile number or bank details is done only after verification at your branch with your ID proof. Please visit your branch, or reply here with which detail needs to change (do not send ID numbers in this chat).\n\nLord's Support Desk",
        ],

        'team' => [
            'title' => 'Referral / placement / downline',
            'match' => 'referr|sponsor|upline|downline|placement|genealogy|team',
            'bot' => true,
            'body' => "Dear Distributor,\n\nThank you for writing to us. We have noted your query about your team / placement.\n\nWe are checking it against the joining records and will update you in this chat.\n\nPlease reply with the Distributor ID concerned and the date of joining.\n\nLord's Support Desk",
        ],

        'login' => [
            'title' => 'Login / missed-call verification',
            'match' => 'login|log in|password|otp|missed call|verif|sign in|கடவுச்சொல்|லாகின்',
            'bot' => true,
            'body' => "Dear Distributor,\n\nThank you for writing to us. We have noted that you have trouble signing in.\n\nThe app verifies your number by a missed call from your registered mobile. Please make sure the SIM of your registered number is in the phone and try again. If it still fails, reply with the message shown on the screen.\n\nPlease do not share your password with anyone.\n\nLord's Support Desk",
        ],

        'app' => [
            'title' => 'App error / not working',
            'match' => 'error|not working|not open|crash|loading|server|software|showing|issue|problem|பிரச்சனை|பிழை',
            'bot' => true,
            'body' => "Dear Distributor,\n\nThank you for writing to us. We are sorry for the trouble.\n\nPlease update the app to the latest version from the store and try again. If the problem continues, reply with the screen where it happens and the message shown, and our team will check it.\n\nLord's Support Desk",
        ],

        'general' => [
            'title' => 'General acknowledgement',
            'match' => null,
            'bot' => true,
            'body' => "Dear Distributor,\n\nThank you for writing to us. We have received your message and our team is checking it. We will update you in this chat.\n\nPlease do not share your password or any OTP with anyone.\n\nLord's Support Desk",
        ],

        // ---- follow-ups (sent by the bot when the user answers it; also usable by the desk) ----

        'received' => [
            'title' => 'Follow-up: details received',
            'match' => null,
            'bot' => true,
            'body' => "Thank you. We have received your details and added them to your case. Our team will check and update you in this chat.\n\nLord's Support Desk",
        ],

        'thanks' => [
            'title' => 'Follow-up: you are welcome',
            'match' => null,
            'bot' => true,
            'body' => "You are welcome. We will update you in this chat. You can write to us here at any time.\n\nLord's Support Desk",
        ],

        // ---- desk only (never sent by the bot) ----

        'need_details' => [
            'title' => 'Desk: need more details',
            'match' => null,
            'bot' => false,
            'body' => "Dear Distributor,\n\nTo check this we need a little more information. Please reply with:\n• the bill number or date,\n• the amount, and\n• the branch concerned.\n\nLord's Support Desk",
        ],

        'under_review' => [
            'title' => 'Desk: under review with accounts',
            'match' => null,
            'bot' => false,
            'body' => "Dear Distributor,\n\nYour case is with our accounts team for verification. We will update you in this chat as soon as it is completed. Thank you for your patience.\n\nLord's Support Desk",
        ],

        'resolved' => [
            'title' => 'Desk: resolved, closing the chat',
            'match' => null,
            'bot' => false,
            'body' => "Dear Distributor,\n\nYour query has been checked and resolved. Please check the app. We are closing this chat; you can write to us again at any time.\n\nThank you,\nLord's Support Desk",
        ],

        // ---- desk, change requests (user 2026-12-23) ----

        'use_form' => [
            'title' => 'Desk: raise it as a change request (form + documents)',
            'match' => null,
            'bot' => false,
            'body' => "Dear Dealer,\n\nA change of mobile number, of name, or of the person holding an ID is taken only through its own request form.\n\nPlease raise a new ticket and choose the category — Mobile Number Change, Name Change / Correction or Switch Account to Another Person. Fill the form and attach:\n• the request letter signed by the distributor and by the dealer,\n• the Aadhaar card, and\n• the PAN card.\n\nWe are closing this chat; the request will be taken up from the new ticket.\n\nLord's Support Desk",
        ],

        'docs_missing' => [
            'title' => 'Desk: change request — documents missing or not clear',
            'match' => null,
            'bot' => false,
            'body' => "Dear Dealer,\n\nWe cannot make this change yet: a document is missing or cannot be read. A change request needs all three:\n• the request letter signed by BOTH the distributor and the dealer,\n• the Aadhaar card, and\n• the PAN card.\n\nPlease add the missing document here and reply in this chat. The request stays open until then.\n\nLord's Support Desk",
        ],

        'change_done' => [
            'title' => 'Desk: change made in the record',
            'match' => null,
            'bot' => false,
            'body' => "Dear Distributor,\n\nThe change you asked for has been made in your record after checking your documents.\n\nIf your mobile number was changed, please sign in to the app again with the new number.\n\nWe are closing this chat; you can write to us again at any time.\n\nLord's Support Desk",
        ],

        'change_refused' => [
            'title' => 'Desk: change request not accepted',
            'match' => null,
            'bot' => false,
            'body' => "Dear Dealer,\n\nWe have checked this request and cannot make the change: the details in the documents do not agree with the request.\n\nIf you have a document that shows otherwise, please raise the request again with it.\n\nLord's Support Desk",
        ],

        // ---- desk, "see it yourself" guides for a dealer (user 2026-12-23) ----

        'guide_earning' => [
            'title' => 'Dealer guide: check it in Track Earning',
            'match' => null,
            'bot' => false,
            'body' => "Dear Dealer,\n\nYou can see this yourself in the billing software: Support & Track → Track Earning.\n\nEnter the Distributor ID (or the mobile number). The screen lists every sales incentive, bill margin and coupon with its date and whether it is pending, approved or paid, and the wallet entries of that distributor.\n\nIf an entry is missing or wrong there, reply in this chat with the bill number and the date, and we will check that entry.\n\nLord's Support Desk",
        ],

        'guide_distributor' => [
            'title' => 'Dealer guide: check it in Track Distributor',
            'match' => null,
            'bot' => false,
            'body' => "Dear Dealer,\n\nYou can see this yourself in the billing software: Support & Track → Track Distributor.\n\nEnter the Distributor ID, the mobile number or the name. The screen shows the profile on record, the bills and contracts, the Gold Saving renewals, the wallet and the tickets of that distributor.\n\nIf something there is wrong, reply in this chat with what is wrong and what it should be.\n\nLord's Support Desk",
        ],

        'guide_qr' => [
            'title' => 'Dealer guide: check it in Track QR',
            'match' => null,
            'bot' => false,
            'body' => "Dear Dealer,\n\nYou can see this yourself in the billing software: Support & Track → Track QR.\n\nEnter the QR code, the bill number, the contract number or the Distributor ID. The screen shows every QR with its value, whether it is pending, redeemed, cancelled or waiting for Head Office, and where and when it was redeemed.\n\nIf a QR is missing or its state is wrong there, reply in this chat with the QR code or the bill number.\n\nLord's Support Desk",
        ],

        'guide_stock' => [
            'title' => 'Dealer guide: check it in Track Stock',
            'match' => null,
            'bot' => false,
            'body' => "Dear Dealer,\n\nYou can see this yourself in the billing software: Support & Track → Track Stock.\n\nThe screen lists every movement of your branch's gold, silver and cash stock in the order it was recorded — bills, redemptions, orders approved, returns — with the balance after each.\n\nIf an entry there is missing or wrong, reply in this chat with its date and the bill / order number.\n\nLord's Support Desk",
        ],

        'no_change' => [
            'title' => 'Desk: checked, figures are correct',
            'match' => null,
            'bot' => false,
            'body' => "Dear Distributor,\n\nWe have checked your case against the records, and the figure shown in the app is correct as per the scheme. If you have a bill or receipt that shows otherwise, please reply with its number and date and we will check again.\n\nLord's Support Desk",
        ],
    ],
];
