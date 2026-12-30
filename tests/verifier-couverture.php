<?php

// Usage : ./service system-tests php /tests/verifier-couverture.php <clover.xml> <seuil en pourcentage>
// PHPUnit n'a pas d'option de seuil : ce script lit son rapport. Une mesure vide est un échec, jamais un succès.

function echec(string $message): never
{
    fwrite(\STDERR, "ÉCHEC : $message\n");

    exit(1);
}

[, $fichier, $seuil] = $_SERVER['argv'] + [1 => '', 2 => ''];
if (!is_numeric($seuil) || $seuil <= 0 || $seuil > 100) {
    echec('usage : php verifier-couverture.php <clover.xml> <seuil, de 1 à 100>');
}

libxml_use_internal_errors(true);
$rapport = is_file($fichier) ? simplexml_load_file($fichier) : false;
if (false === $rapport) {
    echec("« $fichier » n'est pas un rapport lisible.");
}

// Le code de chaque application, vu de son propre conteneur.
const SOURCE = '/app/src/';
$lignes = 0;
$couvertes = 0;
foreach ($rapport->xpath('//file') ?: [] as $classe) {
    if (!str_starts_with((string) $classe['name'], SOURCE)) {
        continue;
    }
    // « stmt » : une ligne qui s'exécute. Les lignes « method » sont des déclarations.
    foreach ($classe->xpath('line[@type="stmt"]') ?: [] as $ligne) {
        ++$lignes;
        $couvertes += (int) $ligne['count'] > 0 ? 1 : 0;
    }
}
if (0 === $lignes) {
    echec('aucune ligne de '.SOURCE." dans « $fichier » : rien n'a été mesuré.");
}

$taux = 100 * $couvertes / $lignes;
$resume = sprintf('%d lignes couvertes sur %d, soit %.2f %% (seuil : %s %%)', $couvertes, $lignes, $taux, $seuil);
if ($taux < (float) $seuil) {
    echec($resume);
}
echo "OK : $resume\n";
