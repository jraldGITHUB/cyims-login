<?php
declare(strict_types=1);

/**
 * SKILL GROUPS -- a free, local helper for the Recommendations page.
 *
 * Sorts skills (and program names) into skill TYPES (food, sewing, welding...)
 * using keyword lists. It makes NO network calls and NO database reads, and it
 * never changes the Gemini prompt. Group affinity is still ordering only;
 * the separate competency reviewer below validates final positive verdicts.
 *
 * What it is used for (all display / ordering only):
 *   1. Ordering the AI to-do list so the likeliest matches are judged first
 *      (the sort hint in $todo), so a time-limited run covers the important
 *      pairs sooner.
 *   2. Showing a "skill type" label next to each skill in the Suggest Programs table.
 *
 * A skill (or program) that fits NO group is never blocked: it just gets no
 * ordering bonus and is judged by the AI exactly as before.
 *
 * KEYWORD RULES (case-insensitive):
 *   'baking'  matches at the START of a word  (baking, baking class) but NOT "feedback".
 *   'cook$'   a trailing $ means the WHOLE word only (cook, but not "cookie").
 *   Tagalog/Bisaya words change with prefixes (luto -> nagluluto, pagluluto), and
 *   matching only checks the start of a word, so list the common forms as separate
 *   keywords (e.g. 'magluto', 'nagluto', 'nagluluto', 'pagluluto').
 *
 * Only list keywords that clearly name a real, trainable ability. Broad words
 * (business, selling, design, art, health, vehicle, office, kitchen...) and
 * words that also appear inside unrelated words were removed on purpose.
 *
 * To add a new skill type or keyword, edit SKILL_GROUPS below. Nothing else
 * needs to change, and no saved verdict is invalidated.
 */

const SKILL_GROUPS = [
    'food' => [
        'label' => 'Food & Baking', 'icon' => '🍳',
        // 'cook' is whole-word only ('cook$') so "cookie" is not matched.
        // 'manok', 'isda' and 'vegetable' are NOT here: "magluto ng manok" is cooking, not farming.
        'skills' => ['baking', 'bakery', 'baker', 'bake', 'bread', 'cake', 'pastry', 'pastries', 'dessert',
                     'cook$', 'cooking', 'cookery', 'chef', 'cater', 'food', 'tinapay',
                     'luto', 'magluto', 'nagluto', 'nagluluto', 'pagluto', 'pagluluto',
                     'magbake', 'nagbebake', 'pagbebake',
                     'coffee', 'espresso', 'barista', 'milk tea', 'dough',
                     'food preserv', 'canning', 'pickl', 'tocino', 'longganisa', 'pag-atsara', 'pag-aatsara', 'dried fish', 'smoked fish', 'pandesal', 'ensaymada', 'keyk', 'torta'],
        'programs' => ['bread', 'pastry', 'bak', 'food', 'cookery', 'cooking', 'cook$', 'cater', 'kitchen', 'culinary', 'beverage', 'barista'],
    ],
    'sewing' => [
        'label' => 'Sewing & Garments', 'icon' => '🧵',
        // 'weaving' and 'basahan' live only in the rugmaking group.
        'skills' => ['sew', 'tahi', 'manahi', 'magtahi', 'pagtahi', 'nagtatahi',
                     'pananahi', 'nananahi', 'tailor', 'dressmak', 'garment', 'embroider', 'burda', 'seamstress',
                     'clothing', 'damit', 'patchwork', 'knit', 'crochet',
                     'fabric cutting', 'pattern draft', 'pattern mak', 'garment alter', 'clothing alter'],
        'programs' => ['dress', 'garment', 'tailor', 'sew', 'apparel'],
    ],
    'beauty' => [
        'label' => 'Beauty & Wellness', 'icon' => '💇',
        // 'nail' was narrowed (it matched carpentry "nailing"). 'gupit' was removed:
        // it also means cutting fabric. 'buhok' / 'hair' already cover haircutting.
        'skills' => ['hair', 'buhok', 'barber', 'salon', 'beard', 'mustache', 'moustache', 'sideburn', 'bungot', 'bigote', 'balbas', 'patilya', 'pag-ahit', 'pag-aahit', 'manicur', 'pedicur', 'nail care', 'nail art', 'makeup',
                     'make-up', 'shav', 'scalp', 'facial', 'massage', 'hilot', 'cosmetic', 'rebond'],
        'programs' => ['beauty', 'hair', 'salon', 'nail', 'barber', 'massage', 'wellness', 'cosmetolog'],
    ],
    'agriculture' => [
        'label' => 'Agriculture & Farming', 'icon' => '🌾',
        // 'plant', 'fish', 'organic', 'soil', 'harvest', 'manok', 'baboy', 'gulay', 'isda',
        // 'rice' and 'vegetable' were narrowed or removed (they also describe cooking).
        'skills' => ['farm', 'bukid', 'magsaka', 'planting', 'plant grow', 'plant propag', 'tanim', 'magtanim',
                     'pagtatanim', 'nagtatanim', 'garden', 'hardin', 'crop', 'palay', 'rice farm', 'compost',
                     'organic farm', 'seedling', 'irrigat', 'kompost', 'vermicompost', 'organikong abono', 'abonong organiko', 'pagpatubo', 'pagtanom', 'ornamental plant', 'livestock', 'poultry', 'piggery', 'animal raising', 'animal husbandry', 'animal feed', 'animal housing', 'fish feeding',
                     'horticult', 'landscap', 'fishpond', 'fish farm', 'fish culture', 'aquacultur',
                     'tilapia', 'hydropon', 'mushroom'],
        'programs' => ['agri', 'farm', 'crop', 'organic', 'garden', 'livestock', 'poultry', 'aquacultur', 'fish', 'hydropon',
                       'animal', 'horticult', 'landscap'],
    ],
    'metalwork' => [
        'label' => 'Welding & Metalwork', 'icon' => '🔧',
        // 'machin' (matched "sewing machine"), 'fabricat' and 'grinding' (matched
        // "coffee grinding") were removed.
        'skills' => ['weld', 'metal', 'steel', 'bakal', 'blacksmith', 'gas cutting', 'iron work', 'machinist', 'lathe'],
        'programs' => ['weld', 'metal', 'machinist', 'shielded'],
    ],
    // Trades. Specific words only: bare 'hand tool' is NOT listed on purpose.
    'construction' => [
        'label' => 'Plumbing, Carpentry & Masonry', 'icon' => '🏗️',
        'skills' => ['plumb', 'carpent', 'mason', 'weld', 'woodwork', 'wood work', 'concrete', 'tiling', 'pipe fit',
                     'karpintero', 'tubero'],
        'programs' => ['plumb', 'carpent', 'mason', 'construction'],
    ],
    'automotive' => [
        'label' => 'Automotive & Engines', 'icon' => '🚗',
        // 'tire', 'drive', 'engine', 'makina', 'mechanic' and 'vehicle' were removed or
        // narrowed: they matched "tired", "driven", "engineering", sewing machines, etc.
        'skills' => ['motorcycle', 'engine repair', 'small engine', 'automotive', 'auto mechanic', 'mekaniko', 'car repair',
                     'tricycle', 'bike repair', 'bicycle', 'oil change', 'vulcaniz', 'driving'],
        'programs' => ['motorcycle', 'small engine', 'automotive', 'mechanic', 'driving'],
    ],
    'electrical' => [
        'label' => 'Electrical & Electronics', 'icon' => '⚙️',
        // 'wire' (matched "wireless"), 'television' and 'rac' were removed.
        'skills' => ['electric', 'kuryente', 'wiring', 'circuit', 'electronic', 'solar', 'appliance', 'aircon',
                     'refriger', 'cellphone repair', 'cp repair', 'phone repair', 'radio repair'],
        'programs' => ['electric', 'wiring', 'electronic', 'solar', 'appliance', 'refriger', 'aircon', 'mobile phone'],
    ],
    'ict' => [
        'label' => 'Computer & ICT', 'icon' => '💻',
        // Removed: bare 'program', 'online', 'office', 'excel' (matched "excellent"),
        // 'code', 'web', 'social media', 'network'.
        'skills' => ['comput', 'laptop', 'typing', 'ms word', 'ms excel', 'powerpoint', 'programming', 'coding',
                     'website', 'web design', 'web develop', 'software', 'data entry', 'ict', 'computer network', 'encod'],
        'programs' => ['comput', 'ict', 'programming', 'web', 'data entry', 'software', 'encod'],
    ],
    'crafts' => [
        'label' => 'Handicrafts', 'icon' => '🎨',
        // Removed: bare 'art', 'music', 'dance', 'sing', 'drawing', 'sining', 'recycl', 'souvenir'
        // (not livelihood training skills).
        'skills' => ['craft', 'handicraft', 'paint art', 'pottery', 'ceramic', 'soap', 'candle', 'bead', 'basket',
                     'abaca', 'bamboo', 'upcycl'],
        'programs' => ['craft', 'handicraft', 'pottery', 'soap', 'bamboo'],
    ],
    'media' => [
        'label' => 'Digital Design & Photography', 'icon' => '📷',
        // Removed: bare 'design', 'editing', 'layout', 'content creat', 'camera' (too broad).
        // 'illustrat' was narrowed to 'digital illustrat' so fashion illustration stays out.
        'skills' => ['canva', 'photoshop', 'photo shop', 'photo edit', 'photograph', 'videograph', 'video edit',
                     'graphic', 'logo', 'poster', 'tarpaulin', 'digital illustrat', 'lightroom', 'animation',
                     'social media content', 'content creation'],
        'programs' => ['photograph', 'graphic', 'animation', 'video', 'multimedia',
                       'canva', 'photoshop', 'photshop', 'content creation', 'social media'],
    ],
    'rugmaking' => [
        'label' => 'Rugmaking & Weaving', 'icon' => '🧶',
        // 'rug' is whole-word only ('rug$', 'rugs$') so "rugby" is not matched.
        'skills' => ['rugmak', 'rug mak', 'rug weav', 'weaving', 'basahan', 'doormat', 'door mat', 'carpet', 'loom',
                     'handloom', 'rag rug', 'tapestry', 'macrame', 'rug$', 'rugs$', 'alpombra', 'pamunas', 'paghabol', 'paghahabi', 'gantsilyo'],
        'programs' => ['rugmak', 'rug$', 'rugs$', 'weav', 'loom', 'carpet', 'handloom'],
    ],
    'business' => [
        'label' => 'Entrepreneurship & Business', 'icon' => '💼',
        // Removed: bare 'business', 'selling', 'sales', 'reselling', 'online selling',
        // 'marketing', 'enterprise' (generic commerce is not a craft skill).
        'skills' => ['entrepreneur', 'enterpreneur', 'negosyo', 'business plan', 'bookkeep', 'accounting',
                     'financial literacy', 'budgeting', 'virtual assistant', 'selling goods online', 'sales records', 'product pricing', 'puhunan', 'pagtatala ng benta', 'pagtala sa mga baligya', 'ledger', 'payroll', 'trial balance',
                     'petty cash', 'accounts receivable', 'accounts payable'],
        'programs' => ['entrepreneur', 'business', 'bookkeep', 'accounting', 'virtual assistant'],
    ],
    'hospitality' => [
        'label' => 'Hospitality & Services', 'icon' => '🛎️',
        // Removed: 'server', 'guide', 'customer service', 'call center', 'restaurant',
        // 'waiter', 'waitress', 'cleaning', 'janitor', 'nanny', 'yaya' (generic or job titles).
        // 'caregiv' lives only in the health group.
        // Program words 'tour', 'travel' and 'event' are fine on the PROGRAM side only:
        // bare 'tour' / 'travel' are NOT skill keywords ("tournament", "traveling").
        'skills' => ['hotel', 'housekeep', 'front desk', 'front office', 'bartend', 'tourism', 'laundry',
                     'tour guid', 'travel agen', 'event plann', 'event coordinat', 'event manage'],
        'programs' => ['hotel', 'housekeep', 'front office', 'food and beverage', 'tourism', 'bartend', 'laundry',
                       'tour', 'travel', 'event'],
    ],
    'health' => [
        'label' => 'Health & Caregiving', 'icon' => '🩺',
        // Removed: bare 'health', 'patient'. 'nurs' was narrowed to 'nursing'
        // (it matched "plant nursery").
        'skills' => ['nursing', 'first aid', 'caregiv', 'midwife', 'bhw', 'barangay health', 'elderly care'],
        'programs' => ['health', 'caregiv', 'nursing', 'first aid'],
    ],
        // ---- ADDED GROUPS (common training programs) ----
    'woodwork' => [
        'label' => 'Furniture & Woodworking', 'icon' => '🪚',
        'skills' => ['furniture', 'cabinet', 'wood carv', 'woodcarv', 'upholster', 'muwebles', 'furniture mak', 'bamboo furniture', 'rattan'],
        'programs' => ['furniture', 'cabinet', 'woodcarv', 'wood carv', 'upholster', 'carpentry'],
    ],
    'painting' => [
        'label' => 'Painting, Tiling & Plastering', 'icon' => '🖌️',
        'skills' => ['house paint', 'wall paint', 'spray paint', 'auto paint', 'painting job', 'pintor',
                     'tile setting', 'tile laying', 'tile install', 'plaster', 'scaffold'],
        'programs' => ['painting', 'tile', 'tiling', 'plaster', 'scaffold'],
    ],
    'driving' => [
        'label' => 'Driving & Transport', 'icon' => '🚚',
        'skills' => ['driving', 'professional driv', 'truck driv', 'tricycle driv', 'driver', 'drayber',
                     'maneho', 'magmaneho', 'nagmamaneho', 'pagmamaneho'],
        'programs' => ['driving', 'driver', 'trucking', 'transport'],
    ],
    'heavy' => [
        'label' => 'Heavy Equipment', 'icon' => '🚜',
        'skills' => ['heavy equipment', 'backhoe', 'excavator', 'bulldozer', 'forklift', 'crane operat',
                     'payloader', 'wheel loader', 'dump truck', 'rigging'],
        'programs' => ['heavy equipment', 'excavat', 'forklift', 'crane', 'rigging', 'bulldozer'],
    ],
    'security' => [
        'label' => 'Security Services', 'icon' => '🛡️',
        'skills' => ['security guard', 'security service', 'guard duty', 'cctv'],
        'programs' => ['security', 'cctv'],
    ],
    'fishery' => [
        'label' => 'Fishing & Fisheries', 'icon' => '🐟',
        'skills' => ['fishing', 'fisherman', 'fisher folk', 'mangingisda', 'pangingisda', 'net mending', 'fish net', 'fish catch'],
        'programs' => ['fisher', 'fishing', 'fish catch'],
    ],
    'meat' => [
        'label' => 'Meat Processing & Slaughtering', 'icon' => '🥩',
        'skills' => ['butcher', 'meat cutting', 'meat process', 'slaughter', 'dressed chicken',
                     'pagkatay', 'pagkakatay', 'magkatay'],
        'programs' => ['meat', 'slaughter', 'butcher'],
    ],
    'childcare' => [
        'label' => 'Child Care & Tutoring', 'icon' => '🧒',
        'skills' => ['child care', 'childcare', 'day care', 'daycare', 'early childhood', 'tutor',
                     'pag-aalaga ng bata', 'nag-aalaga ng bata'],
        'programs' => ['child', 'daycare', 'day care', 'early childhood', 'tutor'],
    ],
    'machining' => [
        'label' => 'Machining & Mechatronics', 'icon' => '🏭',
        'skills' => ['cnc', 'milling machine', 'machine shop', 'tool and die', 'mechatronic', 'machining'],
        'programs' => ['machining', 'cnc', 'mechatronic', 'tool and die'],
    ],
    'printing' => [
        'label' => 'Printing & Garment Printing', 'icon' => '🖨️',
        'skills' => ['screen print', 'silk screen', 'silkscreen', 'sublimation', 'heat press',
                     't-shirt print', 'tshirt print', 'shirt print', 'digital print'],
        'programs' => ['print', 'silk screen', 'silkscreen', 'sublimation'],
    ],
];

/**
 * Builds (once per request) one regex per group per list, so each lookup is a
 * handful of fast preg_match calls instead of rebuilding patterns every time.
 *
 * @return array<string, array{skills: string, programs: string}>
 */
function skill_group_patterns(): array
{
    static $patterns = null;
    if ($patterns !== null) {
        return $patterns;
    }
    $patterns = [];
    foreach (SKILL_GROUPS as $key => $group) {
        $build = static function (array $words): string {
            $parts = array_map(static function ($w): string {
                $w = strtolower($w);
                // Trailing $ = whole word only ("cook$" matches "cook" but not "cookie").
                $wholeWord = substr($w, -1) === '$';
                if ($wholeWord) {
                    $w = substr($w, 0, -1);
                }
                return preg_quote($w, '/') . ($wholeWord ? '(?![a-z])' : '');
            }, $words);
            // (?<![a-z]) = the keyword must start at the beginning of a word.
            return '/(?<![a-z])(?:' . implode('|', $parts) . ')/i';
        };
        $patterns[$key] = ['skills' => $build($group['skills']), 'programs' => $build($group['programs'])];
    }
    return $patterns;
}

/**
 * FUNCTION SUMMARY: Returns the skill type(s) a single skill text belongs to
 * (e.g. "pagbe-bake ng tinapay" -> ['food']). A skill can belong to more than one.
 *
 * @return string[] group keys
 */
function skill_group_ids(string $skillText): array
{
    static $cache = [];
    $text = strtolower(trim($skillText));
    if ($text === '') {
        return [];
    }
    if (isset($cache[$text])) {
        return $cache[$text];
    }
    $found = [];
    foreach (skill_group_patterns() as $key => $p) {
        if (preg_match($p['skills'], $text) === 1) {
            $found[] = $key;
        }
    }
    return $cache[$text] = $found;
}

/**
 * FUNCTION SUMMARY: Returns the skill type(s) a program NAME belongs to
 * (e.g. "Bread and Pastry Production NC II" -> ['food']). Compute it ONCE per
 * program, then reuse it for every skill.
 *
 * @return string[] group keys
 */
function program_group_ids(string $programName): array
{
    static $cache = [];
    $name = strtolower(trim($programName));
    if ($name === '') {
        return [];
    }
    if (isset($cache[$name])) {
        return $cache[$name];
    }
    $found = [];
    foreach (skill_group_patterns() as $key => $p) {
        if (preg_match($p['programs'], $name) === 1) {
            $found[] = $key;
        }
    }
    return $cache[$name] = $found;
}

/**
 * FUNCTION SUMMARY: A small ordering hint. Returns 2 when the skill's type
 * matches the program's type, otherwise 0. Used ONLY to decide which pairs the
 * AI is asked about first; it is never shown, never saved, and never changes a
 * verdict or a match percentage.
 *
 * @param string[] $programGroups result of program_group_ids() for the program
 */
function skill_group_affinity(array $programGroups, string $skillText): int
{
    // Fail-safe: this is only a sorting bonus. A skill in no group, a program in
    // no group, or any unexpected error just means "no bonus" (0) -- the pair is
    // still sent to the AI exactly as before. It can never remove or block a pair.
    try {
        if (empty($programGroups)) {
            return 0;
        }
        return empty(array_intersect($programGroups, skill_group_ids($skillText))) ? 0 : 2;
    } catch (\Throwable $e) {
        return 0;
    }
}

/** FUNCTION SUMMARY: Human label for a group key ("food" -> "Food & Baking"). */
function skill_group_label(string $key): string
{
    return SKILL_GROUPS[$key]['label'] ?? 'Other skills';
}

/** FUNCTION SUMMARY: Emoji for a group key. */
function skill_group_icon(string $key): string
{
    return SKILL_GROUPS[$key]['icon'] ?? '🎓';
}

/**
 * FUNCTION SUMMARY: Groups a list of skill texts by skill type.
 * A skill that fits no type goes under 'other'.
 *
 * @param string[] $skills
 * @return array<string, string[]> group key => skills
 */
function group_skills_by_type(array $skills): array
{
    $grouped = [];
    foreach ($skills as $skill) {
        $ids = skill_group_ids((string) $skill);
        if (empty($ids)) {
            $grouped['other'][] = (string) $skill;
            continue;
        }
        foreach ($ids as $id) {
            $grouped[$id][] = (string) $skill;
        }
    }
    return $grouped;
}

/**
 * OPTIONAL COMPETENCY REVIEWER (separate from display/ordering groups).
 *
 * These broad multilingual linguistic cues were designed after reviewing the
 * types of skills and disagreements in a provisional researcher answer key.
 * They DO NOT contain youth names, IDs, or answers from the test CSV, and they
 * do not read the CSV in production. They are an advisory heuristic, not a
 * substitute for TESDA/program-provider competency standards.
 *
 * A null result means "not confident": retain the Gemini verdict. An explicit
 * 'none' means a known out-of-scope or only generic/unsupported ability.
 *
 * IMPORTANT: Rule-assisted judgments must be evaluated against a *new,
 * independently reviewed held-out* set, not just the key used to draft rules.
 */
function competency_program_id(string $programName): ?string
{
    $name = strtolower(trim($programName));
    if (str_contains($name, 'barber')) return 'barber';
    if (str_contains($name, 'organic agriculture')) return 'organic';
    if (str_contains($name, 'canva') && (str_contains($name, 'photoshop') || str_contains($name, 'photshop'))) return 'digital';
    if (str_contains($name, 'food processing')) return 'processing';
    if (str_contains($name, 'rug mak') || $name === 'rug making') return 'rug';
    if (str_contains($name, 'bread') && str_contains($name, 'pastry')) return 'pastry';
    if (str_contains($name, 'entrepreneurship')) return 'business';
    return null;  // Other, custom programs stay entirely with Gemini.
}

/**
 * Each regex describes an actual TECHNIQUE or context, not a broad industry.
 * Subpatterns are intentionally not tied to the original names or row IDs.
 * Patterns may be extended when an independent reviewer validates them.
 *
 * @return array<string, array{direct: string[], related: string[], minor: string[]}>
 */
function competency_match_patterns(): array
{
    return [
        'barber' => [
            'direct' => ['~\b(?:hair\s*cuts?|cut(?:ting)?\s+(?:(?:men|women|children)[’\']s\s+)?hair|hair\s+clippers?|clippers?\s+(?:on|sa)\s+(?:hair|buhok)|fade\s+(?:haircut|na\s+gupit)|(?:grooming|trimming|shaving|shave)\s+(?:beards?|mustaches?|moustaches?|sideburns?)|beard\s+grooming|styling\s+men[’\']s\s+hair|paggugupit\s+ng\s+buhok|paggunting\s+(?:og\s+)?buhok|pag-a?ahit\s+(?:(?:ng|og)\s+)?(?:balbas|bungot)|pag-ayo\s+sa\s+bungot|pag-aayos\s+ng\s+bigote)\b~iu'],
            'related' => ['~\b(?:hair\s+(?:coloring|colouring|treatments?|styling)|colou?ring\s+hair|braiding\s+hair|shaping\s+eyebrows?|eyebrow\s+shaping|scalp\s+massages?|beauty\s+salon)\b~iu'],
            'minor' => ['~\b(?:washing\s+hair|brushing\s+(?:siblings[’\']?\s+)?hair|facial\s+massages?|(?:disinfect(?:ing)?|sanitiz(?:e|ing)|sanitis(?:e|ing)|clean(?:ing)?)\s+(?:(?:the|my)\s+)?(?:barber(?:ing)?\s+(?:tools|equipment)|hair\s+clippers?))\b~iu'],
            'none' => ['~\b(?:manicure|pedicure|nail\s+art|nail\s+care|cutting\s+grass)\b~iu'],
        ],
        'organic' => [
            'direct' => ['~\b(?:compost(?:ing)?|kompost|vermicompost(?:ing)?|organikong\s+abono|abonong\s+organiko|organic\s+fertili[sz]er|organic\s+(?:vegetables?|rice|farm(?:ing)?|crops?|garden(?:ing)?)|natural\s+pest\s+repellents?|organic\s+pest\s+management|raising\s+vegetable\s+seedlings|seedlings?\s+in\s+a\s+nursery|pagpatubo\s+og\s+binhi|growing\s+herbs\s+organically|weeding\s+and\s+watering\s+farm|weeding\s+farm|pag-atiman\s+sa\s+organikong\s+tanaman|planting\s+vegetables\s+without\s+chemicals|pagtatanim\s+ng\s+(?:gulay\s+nang\s+walang\s+kemikal|palay\s+nang\s+organiko)|pagtanom\s+og\s+utanon\s+nga\s+walay\s+kemikal)\b~iu'],
            'related' => ['~\b(?:fruit\s+orchards?|backyard\s+gardens?|planting\s+ornamental|harvesting\s+crops|picking\s+fruits?\s+from\s+trees|raising\s+(?:goats?|hogs?|pigs?|(?:backyard\s+)?chickens?)|livestock\s+raising)\b~iu'],
            'minor' => ['~\b(?:cutting\s+grass|watering\s+plants\s+at\s+home|washing\s+fruits?|collecting\s+fallen\s+leaves|sorting\s+vegetables|digging\s+holes|(?:culturing|raising)\s+tilapia|fishpond\s+culture)\b~iu'],
            'none' => ['~\b(?:(?:cleaning|sweeping|raking)\s+(?:the\s+)?yard|peeling\s+vegetables|slicing\s+vegetables|pickling\s+(?:fruits?|vegetables?))\b~iu'],
        ],
        'digital' => [
            'direct' => ['~\b(?:(?:creat(?:ing|e)|mak(?:ing|e)|design(?:ing)?|edit(?:ing)?|pag-?edit|paghimo|paggawa|pagdidisenyo|pagdisenyo|retouch(?:ing)?|remov(?:ing|e))\b.{0,65}\b(?:canva|photoshop|photshop)|editing\s+photos|photo\s+editing|removing\s+photo\s+backgrounds?|retouching\s+portraits|designing\s+(?:posters?|tarpaulins?|invitations?|logos?)|graphic\s+(?:design|layout)|making\s+infographics|social\s+media\s+graphics|pagdisenyo\s+og\s+tarpaulin|pag-eedit\s+ng\s+larawan|pagdidisenyo\s+ng\s+logo|pagtangtang\s+sa\s+background\s+sa\s+litrato)\b~iu'],
            'related' => ['~\b(?:drawing\s+digital\s+illustrations?|designing\s+t-shirt\s+prints?|taking\s+product\s+photos?|sketching\s+logos?\s+by\s+hand|editing\s+videos\s+on\s+(?:a\s+)?phone|lettering\s+and\s+calligraphy)\b~iu'],
            'minor' => ['~\b(?:drawing\s+in\s+a\s+notebook|making\s+powerpoint\s+presentations?|making\s+short\s+videos|promoting\s+a\s+small\s+business\s+online)\b~iu'],
            'none' => ['~\b(?:encoding\s+documents|microsoft\s+word|selling\s+goods\s+online|using\s+facebook|sending\s+files\s+by\s+email|typing\s+on\s+a\s+computer|taking\s+selfies)\b~iu'],
        ],
        'processing' => [
            'direct' => ['~\b(?:preserving\s+food|food\s+preservation|pickl(?:e|ing)|paggawa\s+ng\s+jam|making\s+(?:homemade\s+)?jams?|canning|cur(?:ing|ed)\s+(?:meat|fish)|making\s+(?:tocino|longganisa|banana\s+chips|dried\s+fish|smoked\s+fish|coconut\s+candies|virgin\s+coconut\s+oil|sweet\s+fillings|ice\s+candy)|paghimo\s+og\s+tocino|pagbuhat\s+og\s+banana\s+chips|paggawa\s+ng\s+tocino|pagpauga\s+og\s+isda|pagtutuyo\s+ng\s+isda|pag-atsara|pag-aatsara|drying\s+(?:mangoes|fish|fruits)|packaging\s+processed\s+food|food\s+processing\s+and\s+packaging)\b~iu'],
            'related' => ['~\b(?:baking|bake|bread\s+loaves|pastry\s+dough|making\s+(?:cookies|biscuits|egg\s+pie|puto|gelatin\s+desserts|turon|leche\s+flan)|cooking\s+(?:meals|filipino\s+viands|in\s+large\s+batches|kakanin)|boiling\s+and\s+frying|slicing\s+vegetables\s+for\s+catering|butchering\s+chicken|preparing\s+(?:desserts|school\s+snacks)|peeling\s+vegetables|paggawa\s+ng\s+masa\s+para\s+sa\s+pandesal|pagbe-bake\s+ng\s+tinapay|paghimo\s+og\s+(?:cake|tinapay)|paggawa\s+ng\s+keyk\s+sa\s+oven|pagluto\s+og\s+pandesal|pagbuhat\s+og\s+cookies)\b~iu'],
            'minor' => ['~\b(?:cleaning\s+kitchen\s+tools|washing\s+fruits|sorting\s+vegetables|storing\s+food|cooking\s+rice|using\s+an\s+oven\s+for\s+home\s+cooking|making\s+coffee\s+and\s+tea|preparing\s+food\s+for\s+visitors|decorating\s+cakes|pagdedekorasyon\s+ng\s+keyk|pagdekorasyon\s+og\s+torta)\b~iu'],
            'none' => ['~\b(?:carrying\s+food\s+boxes|helping\s+with\s+family\s+cooking|selling\s+cooked\s+meals|raising\s+(?:goats|hogs|pigs|(?:backyard\s+)?chickens)|raising\s+vegetable\s+seedlings|growing\s+organic\s+vegetables|(?:making\s+)?vermicompost|fruit\s+orchard|picking\s+fruits\s+from\s+trees)\b~iu'],
        ],
        'rug' => [
            'direct' => ['~\b(?:rug\s*making|rug\s+weaving|weav(?:e|ing)\s+(?:rugs|doormats)|(?:mak(?:e|ing)|crochet(?:ing)?|braid(?:ing)?|hook(?:ing)?)\s+(?:woven\s+)?(?:rag\s+)?rugs|foot\s*mats?\s+from\s+fabric|paghimo\s+og\s+(?:alpombra|pamunas\s+sa\s+tiil)|basahan\s+mula\s+sa\s+retaso|retaso\s+para\s+sa\s+basahan|paghabol\s+og\s+(?:alpombra|banig\s+nga\s+pamunas)|paghahabi\s+ng\s+pamunas|paggantsilyo\s+ng\s+alpombra)\b~iu'],
            'related' => ['~\b(?:sewing\s+patchwork\s+blankets|embroidering\s+cloth|sewing\s+cushion\s+covers|weaving\s+baskets|macram[eé]|knitting\s+scarves|crocheting\s+bags|handmade\s+cloth\s+slippers|patchwork\s+blankets)\b~iu'],
            'minor' => ['~\b(?:sewing\s+buttons|mending\s+torn\s+clothes|collecting\s+scrap\s+cloth|sorting\s+old\s+clothes|basic\s+stitching)\b~iu'],
            'none' => ['~\b(?:cutting\s+paper\s+with\s+scissors|folding\s+towels)\b~iu'],
        ],
        'pastry' => [
            'direct' => ['~\b(?:baking|bake|bread\s+loaf|bread\s+loaves|cake\s+decorat(?:ing|ion)|decorating\s+cakes|making\s+(?:cookies|biscuits|egg\s+pie|pastry\s+dough)|pandesal|ensaymada|chiffon\s+cakes?|pastry\s+dough|paggawa\s+ng\s+masa\s+para\s+sa\s+pandesal|pagbe-bake\s+ng\s+tinapay|paghimo\s+og\s+(?:cake|tinapay)|paggawa\s+ng\s+keyk|pagdedekorasyon\s+ng\s+keyk|pagdekorasyon\s+og\s+torta|pagbuhat\s+og\s+cookies|egg\s+pie|pie\s+crust)\b~iu'],
            'related' => ['~\b(?:cooking\s+(?:meals|filipino\s+viands|in\s+large\s+batches|kakanin)|boiling\s+and\s+frying|preparing\s+(?:desserts|school\s+snacks)|making\s+(?:sweet\s+fillings|puto|gelatin\s+desserts|turon|banana\s+cue|leche\s+flan|homemade\s+jams?|coconut\s+candies|jam)|kakanin|bibingka|paggawa\s+ng\s+jam|preparing\s+sweet\s+fillings)\b~iu'],
            'minor' => ['~\b(?:using\s+an\s+oven\s+for\s+home\s+cooking|making\s+coffee\s+and\s+tea|preparing\s+food\s+for\s+visitors|cleaning\s+kitchen\s+tools|cooking\s+rice)\b~iu'],
            'none' => ['~\b(?:peeling\s+vegetables|slicing\s+vegetables\s+for\s+catering|butchering\s+chicken|storing\s+food\s+at\s+home|carrying\s+food\s+boxes|helping\s+with\s+family\s+cooking|selling\s+cooked\s+meals|making\s+ice\s+candy)\b~iu'],
        ],
        'business' => [
            'direct' => ['~\b(?:business\s+plans?|plano\s+sa\s+(?:gamay\s+nga\s+)?negosyo|planning\s+a\s+small\s+business|running\s+a\s+(?:mobile\s+load\s+)?business|manag(?:e|ing)\s+(?:a\s+)?(?:small\s+)?(?:business|sari-sari\s+store|store)|pamamahala\s+ng\s+maliit\s+na\s+tindahan|pagdumala\s+sa\s+sari-sari|puhunan\s+(?:at\s+tubo|ug\s+kita)|computing\s+(?:capital|business\s+costs|business\s+profit)|pricing\s+products|product\s+costing|keeping\s+sales\s+records|sales\s+(?:records|tracking)|pagtatala\s+ng\s+benta|pagtala\s+sa\s+mga\s+baligya|bookkeeping|buying\s+and\s+reselling|selling\s+goods\s+online|managing\s+an\s+online\s+store|small\s+business\s+inventory|inventory\s+of\s+a\s+small\s+business|promoting\s+a\s+small\s+business\s+online)\b~iu'],
            'related' => ['~\b(?:selling\s+(?:products|snacks)\s+(?:at\s+school|door\s+to\s+door)|working\s+as\s+a\s+store\s+cashier|tending\s+a\s+market\s+stall|bargaining\s+at\s+the\s+market|handling\s+customer\s+orders|greeting\s+and\s+serving\s+customers|delivering\s+orders\s+to\s+customers|saving\s+capital\s+for\s+a\s+small\s+business|business\s+marketing\s+(?:campaign|content)|selling\s+cooked\s+meals\s+at\s+a\s+carinderia|taking\s+product\s+photos|sketching\s+logos\s+by\s+hand|designing\s+(?:posters|tarpaulin\s+layouts)|creating\s+logos|social\s+media\s+graphics|pagdidisenyo\s+ng\s+logo|paghimo\s+og\s+logo|pagdisenyo\s+og\s+tarpaulin)\b~iu'],
            'minor' => ['~\b(?:counting\s+money|helping\s+in\s+a\s+family\s+store|making\s+powerpoint\s+presentations|drawing\s+digital\s+illustrations|designing\s+(?:invitations|t-shirt\s+prints)|photo\s+editing|editing\s+photos|retouching\s+portraits|removing\s+photo\s+backgrounds|pag-?edit\s+og\s+litrato|pag-eedit\s+ng\s+larawan|pagtangtang\s+sa\s+background|paggawa\s+ng\s+imbitasyon|lettering\s+and\s+calligraphy|making\s+short\s+videos)\b~iu'],
            'none' => ['~\b(?:embroidering\s+cloth|cooking\s+in\s+large\s+batches|packaging\s+processed\s+food)\b~iu'],
        ],
        
    ];
}

/**
 * Detect explicit denials and learning intent, not a bare "not" or "without".
 * The latter can describe genuine skills (e.g. planting without chemicals).
 * A negated statement is never affirmative evidence for a competency.
 */
function competency_non_demonstrated(string $text): bool
{
    if (preg_match('~^\s*(?:(?:i|we)\s+(?:am|are)\s+)?not\s+(?!only\b)[a-z]+ing\b~iu', $text) === 1) return true;
    return preg_match('~\b(?:cannot|can\s+not\b(?!\s+only\b)|can[’\']t|unable\s+to|not\s+able\s+to|(?:do|does|did)\s+not\s+(?:know|have\s+(?:(?:any|prior)\s+)?experience|(?:yet\s+)?(?:bake|cook|cut|sew|grow|make|edit|weave|plant|shave))|(?:don|doesn|didn)[’\']t\s+(?:know|have\s+(?:(?:any|prior)\s+)?experience|(?:yet\s+)?(?:bake|cook|cut|sew|grow|make|edit|weave|plant|shave))|no\s+(?:prior\s+)?experience|(?:have|has)\s+never|never\s+(?:tried|learned|baked|cooked|cut|made|edited|planted|sewn)|(?:have|has)\s+not\s+(?:learned|tried|practiced)|(?:haven|hasn)[’\']t\s+(?:learned|tried|practiced)|want(?:s)?\s+to\s+learn|interested\s+in|hop(?:e|ing)\s+to\s+learn|(?:still\s+)?learning\s+(?:how\s+)?to|not\s+(?:yet\s+)?trained\s+in|hindi\s+(?:(?:pa|ako|ko)\s+)*(?:marunong|alam)|di\s+(?:(?:pa|ako|ko)\s+)*(?:marunong|alam)|dili\s+(?:(?:pa|ko|ako)\s+)*(?:kabalo|kahibalo|kahibaw)|wala(?:ng|y)?\s+(?:(?:ko|koy|akong)\s+)?(?:karanasan|kasinatian)|gusto\s+(?:kong\s+|ko\s+)?(?:matuto|makat-on))\b~iu', $text) === 1;
}

/** Split only independently introduced abilities; preserve coordinated verbs
 * with a shared object (e.g. "boiling and frying food") and technical phrases.
 * Negation/intent extends over additive phrases until an explicit reset.
 */
function competency_context_clauses(string $text): array
{
    $action = '(?:[a-z]+ing\b|(?:pag(?:gawa|himo|luto|tanom|tatanim|gunting|gugupit|habol|hahabi|tahi|[ -]?edit|disenyo|didisenyo|[ -]?ahit|[ -]?ayo)\w*)\b|(?:i|we|ako)\s+(?:can|know|do|have|am|are|don|cannot|can[’\']t|not)\b|(?:can|cannot|never|unable|want|interested|hindi|dili|wala|not)\b)';
    $parts = preg_split('~\s*(\b(?:but|however|although|pero|apan)\b\s*|\b(?:and|ug|at)\b\s+(?=' . $action . '))~iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
    if (!$parts || count($parts) < 3) return [$text];
    $out = [];
    $current = array_shift($parts);
    while (count($parts) >= 2) {
        $join = array_shift($parts);
        $next = array_shift($parts);
        $contrast = preg_match('~\b(?:but|however|although|pero|apan)\b~iu', $join) === 1;
        $affirmativeReset = preg_match('~^(?:(?:i|we)\s+(?:can\b(?!\s+not\b)|know\s+how\s+to|have\s+experience)|(?:can\b(?!\s+not\b)|know\s+how\s+to)|marunong\s+ako|kabalo\s+ko)~iu', trim($next)) === 1 && !competency_non_demonstrated($next);
        $sharedObject = preg_match('~^(?:(?:i|we)\s+(?:can\s+)?)?(?:[a-z]+ing|[a-z]+)$~iu', trim($current)) === 1;
        // "not only ... but also ..." is not a denial.
        $notOnly = preg_match('~\bnot\s+only\b~iu', $current) === 1 && preg_match('~^also\b~iu', trim($next)) === 1;
        if ($notOnly || (!$contrast && ($sharedObject || (competency_non_demonstrated($current) && !$affirmativeReset)))) {
            $current .= ' ' . trim($join) . ' ' . trim($next);
            continue;
        }
        $out[] = trim($current);
        $current = trim($next);
    }
    if ($parts) $current .= ' ' . implode(' ', $parts);
    $out[] = trim($current);
    return array_values(array_filter($out, static fn($part) => $part !== ''));
}

/** Local validation of one entry; mixed skills are judged independently.
 * A positive clause cannot be erased by an unrelated clause. An unrecognized
 * clause is uncertain, not grounds for a hard rejection of the whole entry.
 */
function competency_keyword_classification(string $programName, string $skillText): ?array
{
    if (competency_program_id($programName) === null || trim($skillText) === '') return null;
    $rank = ['none' => 0, 'minor' => 1, 'related' => 2, 'direct' => 3];
    $best = null;
    $uncertain = false;
    foreach (competency_context_clauses(trim($skillText)) as $clause) {
        $verdict = competency_non_demonstrated($clause)
            ? ['match_type' => 'none', 'match_percent' => 0, 'explanation' => '']
            : competency_classify_affirmative($programName, $clause);
        if ($verdict === null) { $uncertain = true; continue; }
        if ($best === null || $rank[$verdict['match_type']] > $rank[$best['match_type']]) $best = $verdict;
    }
    if ($best === null || ($best['match_type'] === 'none' && $uncertain)) return null;
    return $best;
}

/** Food preparation using organic produce is not cultivation. Keep the
 * original agriculture rules for actual growing/farming descriptions. */
function competency_organic_ingredient_only(string $skill): bool
{
    return preg_match('~\b(?:cook(?:ing)?|bake|baking|boil(?:ing)?|fry(?:ing)?|steam(?:ing)?|roast(?:ing)?|grill(?:ing)?|chop(?:ping)?|slic(?:e|ing)|peel(?:ing)?|pickl(?:e|ing)|prepar(?:e|ing)|magluto|pagluluto|pagluto|nagluluto)\b.{0,80}\b(?:organic\s+(?:vegetables?|rice|crops?|produce|herbs?)|organikong\s+(?:gulay|palay|utanon))\b~iu', $skill) === 1
        && preg_match('~\b(?:grow(?:ing)?|plant(?:ing)?|cultivat(?:e|ing)|farming|harvest(?:ing)?|compost(?:ing)?|pagtatanim|pagtanom|pagpatubo)\b~iu', $skill) !== 1;
}

/** Original positive, negative and cross-sector competency rules, applied
 * only to a contextually affirmative clause. */
function competency_classify_affirmative(string $programName, string $skillText): ?array
{
    $program = competency_program_id($programName);
    $skill = trim($skillText);
    if ($program === null || $skill === '') return null;
    if ($program === 'organic' && competency_organic_ingredient_only($skill)) {
        return ['match_type' => 'none', 'match_percent' => 0, 'explanation' => ''];
    }
    $rules = competency_match_patterns();
    // Tool sanitation is supporting evidence, not evidence of operating clippers.
    // Mask just that phrase for Direct checks; other real barber abilities remain.
    $directSkill = $program === 'barber'
        ? (preg_replace('~\b(?:disinfect(?:ing)?|sanitiz(?:e|ing)|sanitis(?:e|ing)|clean(?:ing)?)\s+(?:(?:the|my)\s+)?(?:barber(?:ing)?\s+(?:tools|equipment)|hair\s+clippers?)\b~iu', ' ', $skill) ?? $skill)
        : $skill;
    foreach (['direct' => 85, 'related' => 55, 'minor' => 25] as $type => $score) {
        foreach ($rules[$program][$type] as $pattern) {
            if (preg_match($pattern, $type === 'direct' ? $directSkill : $skill) === 1) {
                $message = $type === 'direct'
                    ? 'The demonstrated ability matches a core competency of the training program.'
                    : ($type === 'related'
                        ? 'The demonstrated ability has an identifiable transferable competency for this training program.'
                        : 'The demonstrated ability has only a limited, specific transferable connection to this training program.');
                return ['match_type' => $type, 'match_percent' => $score, 'explanation' => 'Skill: ' . $skill . '. ' . $message . ' Program: ' . $programName . '.'];
            }
        }
    }

    foreach ($rules[$program]['none'] ?? [] as $pattern) {
        if (preg_match($pattern, $skill) === 1) {
            return ['match_type' => 'none', 'match_percent' => 0, 'explanation' => ''];
        }
    }

    // Reject some unsupported cross-sector matches where the available wording
    // clearly demonstrates a different core craft, with no transfer cue for this
    // program. This is deliberately narrower than "no shared keyword = none".
    // Do not use this to make definitive judgments about unknown skills.
    $distinct = [
        'barber' => ['organic', 'processing', 'pastry', 'rug', 'business', 'digital'],
        'organic' => ['processing', 'pastry', 'rug', 'barber', 'business'],
        'digital' => ['organic', 'processing', 'pastry', 'rug', 'barber', 'business'],
        'processing' => ['organic', 'rug', 'barber', 'business'],
        'rug' => ['organic', 'processing', 'pastry', 'barber', 'business', 'digital'],
        'pastry' => ['processing', 'organic', 'rug', 'barber', 'business'],
        'business' => ['organic', 'processing', 'pastry', 'rug', 'barber'],
    ];
    foreach ($distinct[$program] ?? [] as $otherProgram) {
        if ($otherProgram === 'organic' && competency_organic_ingredient_only($skill)) continue;
        foreach ($rules[$otherProgram]['direct'] as $pattern) {
            if (preg_match($pattern, $skill) === 1) {
                return ['match_type' => 'none', 'match_percent' => 0, 'explanation' => ''];
            }
        }
    }
    return null;
}

/**
 * Conservative post-validation of one normalized Gemini verdict.
 *
 * Default mode only downgrades an overstated existing Gemini recommendation;
 * validated mode also corrects understated existing positive labels, but does not
 * turn a Gemini none into a recommendation. Use it for final positive validation.
 * it does not create new recommendations or turn ambiguous text into a match.
 * The optional 'replace' mode lets a well-tested local rule replace Gemini's
 * label, but must be validated with data NOT used to design the rules.
 *
 * @param array<string,mixed> $verdict Result of normalize_verdict()
 * @return array<string,mixed>
 */
function competency_review_verdict(string $programName, string $skillText, array $verdict, string $mode = 'conservative'): array
{
    $local = competency_keyword_classification($programName, $skillText);
    if ($local === null) return $verdict;

    $order = ['none' => 0, 'minor' => 1, 'related' => 2, 'direct' => 3];
    $before = (string) ($verdict['match_type'] ?? 'none');
    $target = $local['match_type'];
    if (!isset($order[$before])) $before = 'none';
    if ($mode === 'validated' && $before === 'none') return $verdict;
    if (!in_array($mode, ['replace', 'validated'], true) && $order[$target] >= $order[$before]) return $verdict;
    if ($before === $target) return $verdict;

    $verdict['match_type'] = $target;
    $verdict['keyword_assist'] = true;
    if ($target === 'none') {
        $verdict['match_percent'] = 0;
        $verdict['matched_skills'] = [];
        $verdict['matched_interests'] = [];
        $verdict['explanation'] = '';
    } else {
        $verdict['match_percent'] = $local['match_percent'];
        // Only evidence actually present in the original skill string.
        $verdict['matched_skills'] = [$skillText];
        $verdict['matched_interests'] = [];
        $verdict['explanation'] = $local['explanation'];
    }
    return $verdict;
}

/**
 * Optional fallback for an explicitly evaluated Gemini none. Never use a
 * shared group or raw overlap score to create a recommendation. Unknown is
 * null, not Minor. Minor fallback is disabled by default.
 * Call only after an actual Gemini verdict exists, never for missing results.
 */
function competency_keyword_fallback(string $programName, string $skillText, array $verdict, bool $includeMinor = false): ?array
{
    if (($verdict['match_type'] ?? null) !== 'none') return null;
    $local = competency_keyword_classification($programName, $skillText);
    if ($local === null || $local['match_type'] === 'none') return null;
    if (!$includeMinor && $local['match_type'] === 'minor') return null;
    return array_replace($verdict, $local, [
        'matched_skills' => [$skillText],
        'matched_interests' => [],
        'keyword_assist' => true,
    ]);
}

/**
 * Single entry point for NEW recommendation results, using a RAW, normalized
 * Gemini/cache verdict. Do not pass a previously fabricated group-only match.
 * null means no verdict exists yet; caller must not fabricate a recommendation.
 * Group affinity remains ordering/display only.
 */
function competency_finalize_verdict(string $programName, string $skillText, ?array $verdict, bool $allowKeywordFallback = false, bool $includeMinor = false): ?array
{
    if ($verdict === null) return null;
    if (($verdict['match_type'] ?? null) === 'none') {
        return $allowKeywordFallback
            ? (competency_keyword_fallback($programName, $skillText, $verdict, $includeMinor) ?? $verdict)
            : $verdict;
    }
    return competency_review_verdict($programName, $skillText, $verdict, 'validated');
}
