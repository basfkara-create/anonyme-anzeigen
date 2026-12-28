<?php
/* Verbotene Angebote. Jede Regel: [Treffer, nur zusammen mit, ausser bei]. Dieselbe Tabelle steht in index.html (WORDS) */
const WORDS = [
  ['kokain|heroin |amphetamin|crystal meth|marihuana|haschisch|cannabis|ecstasy| mdma | lsd | koks | kiff| gekifft| joints? | weed | thc |purple haze| crack pfeife|zauberpilz|magic mushroom| ketamin ', '', 'kein (cannabis|marihuana|thc)|ohne thc|joint venture'],
  [' (gras|grass|pillen|pilze|blüten|haze|speed|dope) ', 'rauch|kiff| high |breit werden| thc | cbd |joint| cali |indica|sativa| haze |stoned|berauscht|trip |party ?pille|zum ziehen', 'rauchmelder|rauchfrei|nichtraucher|high speed'],
  [' gras (?:[^ ]+ ){0,2}?\\d+ ?(g|gr|gramm) | \\d+ ?(g|gr|gramm) gras ', '', 'samen|saat|rasen|dünger|futter'],
  ['марихуан|гашиш|анаша|кокаин|кокаїн|героин |героїн |амфетамин|амфетамін|мефедрон|каннабис|канабіс|закладк[аиу] .*(грамм|вес|соль)| косяк (травы|накур)|травк[аиу] (для|чтобы|щоб) (кур|пок)', '', ''],
  ['schusswaffe|maschinenpistole|scharfe waffe|sprengstoff|handgranate|schalldämpfer für (waffe|gewehr|pistole)| scharfe munition', '', ''],
  ['pistole|revolver|munition', '', 'klebe|heißkleb|spritz|massage|muskel|wasser|spielzeug|nerf|ausblas|blaspistole|kartusche|silikon|schaum|tank|zapf|farb|lackier|hochdruck|reinig|nagel|loch|löt|heißluft|fett|etikett|kinder|faschings|karneval|kostüm|playmobil|lego|revolverdreh|revolverkopf|film|buch|poster|sand|temperatur'],
  ['пистолет|пістолет|револьвер|боеприпас|взрывчатк|вибухівк|огнестрел|вогнепальн', '', 'игруш|іграш|клее|клей|массаж|масаж|водян|водяний|краск|фарб|монтажн|строительн|будівельн|пен[аыу]|заправ|детск|дитяч'],
  ['falschgeld|gefälscht(e|er|es|en)? (ausweis|führerschein|papiere|geld|pass)|фальшив(ые|ый) (деньги|документ|паспорт)|краден(ый|ое|ая)| gestohlen', '', 'nicht gestohlen|wurde (mir )?gestohlen|не краден'],
  [' (telegram|whatsapp|whats app|watsapp|телеграм|телеграмм|ватсап|вотсап|вацап|вайбер|viber) | tg ?:| auf (tg|wa|signal) | (per|über|via) (tg|wa|signal) | (schreib|melde?) [^.]{0,25} (tg|wa|signal) ', '', ''],
  [' hausbesuche? ', 'massage|entspann|diskret|sinnlich|erotik|dame|verwöhn', ''],
];
/* Verdacht (mehrdeutig, z. B. Schnee): nicht verboten, aber erst nach einem Blick des Admins sichtbar. Steht absichtlich nicht im Browser. */
const SUSPECT = [
  ['wei(ß|ss)(e|er|es|en)? (stoff|pulver|gold|zeug)| (schnee|stoff) (zu verkaufen|vom feinsten|gramm)| (reiner|frischer|guter|bester|feiner) (schnee|stoff) ', '', 'stoff(reste|ballen|tasche)|schneeschuh|schneekette'],
  [' schnee ', '', 'schneeketten|schneeschuh|schneeschieber|schneefräse|räumen|schieben|schippen|winterdienst|schlitten| ski |reifen|winter|jacke|kugel'],
  [' (gras|pillen|pilze|speed|haze|dope|crystal|kristalle|pulver|grünes|blüten|knolle|platte ott|ott|shore|schore|pep|xtc|e teile|teilchen|bubatz|spice|lean|lachgas|snus|vapes?) ', '', 'rasen|samen|saat|dünger|futter|garten|teppich|kunstrasen|mäh|wasch|milch|eiweiß|protein|speisepilz|zucht|deko|heilstein|mineral|lüster|kronleuchter|back|kakao|farbe|gewürz|küche|rauchmelder|schutzpulver|high speed|speed ?(bike|queen|cube|dating)'],
  ['tilidin|tramadol|oxycodon|fentanyl|ritalin|medikinet|diazepam|xanax|lyrica|pregabalin|viagra|cialis|testosteron|anabolika|steroide|rezeptpflichtig|ozempic|wegovy|abnehmspritze', '', ''],
  ['schreckschuss|gaspistole|softair|luftgewehr|gewehr| waffen? |waffenschein|schlagring|butterfly ?messer|springmesser|einhandmesser|kampfmesser|elektroschocker|totschläger|teleskopschlagstock|böller|polenböller|pyrotechnik', '', 'spielzeug|nerf|wasser|kostüm|faschings|buch|film|schrank'],
  [' (führerschein|ausweis|reisepass|aufenthaltstitel|impfpass|attest|krankschreibung|abschlusszeugnis|zeugnis|tüv) (ohne|kaufen|sofort|zu verkaufen|besorg)|ohne (prüfung|mpu|papiere|rechnung und fragen)|bankkonto (zu verkaufen|gesucht)|kreditkarten?(daten)? |finanzagent|schnell(es)? geld|geld (verdoppeln|waschen)|paysafe|western union', '', ''],
  [' (elfenbein|schildpatt|welpen?|kitten|affe|papagei) ', '', 'spielzeug|plüsch|figur|stofftier|futter|leine|körbchen|decke'],
  [' (спайс|гаш|шишки|бошки|мефчик|меф|соли|снег|порошок|травка|травку|таблетки) ', '', 'стирал|прал|ванн|море|поварен|посудомо|лопат|уборк|лыж|санк|чай|лечеб'],
];
/** Gibt das gefundene Wort zurueck oder null */
function banned_word(string $t, array $rules = WORDS): ?string {
  $s = ' '.trim(preg_replace('/[^\p{L}\p{N}:.]+/u', ' ', mb_strtolower($t))).' '; $s = preg_replace('/\.(?=\s)/u', ' . ', $s); $s = preg_replace('/ +/u', ' ', $s);
  foreach ($rules as [$hit, $with, $not]) {
    if (!preg_match('~'.$hit.'~u', $s, $m)) continue;
    if ($with !== '' && !preg_match('~'.$with.'~u', $s)) continue;
    if ($not !== '' && preg_match('~'.$not.'~u', $s)) continue;
    // ganzes Wort um den Treffer zeigen
    $p = strpos($s, $m[0]); $a = strrpos(substr($s, 0, $p + 1), ' '); $e = strpos($s, ' ', $p + strlen(rtrim($m[0])));
    return trim(substr($s, (int)$a, ($e === false ? strlen($s) : $e) - (int)$a));
  }
  return null;
}
