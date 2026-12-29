<?php

namespace App\Tests\Support;

/**
 * Les classes de src/, déduites des noms de fichiers : ce que les tests de forme doivent parcourir.
 */
final class SourceClasses
{
    private const SOURCE = __DIR__.'/../../src';

    /**
     * @param string $pattern un dossier de src/, avec jokers ; tout src/ s'il est vide
     *
     * @return array<class-string, string> le chemin de chaque fichier, par nom complet de classe
     */
    public static function under(string $pattern = ''): array
    {
        $classes = [];
        foreach ((array) glob(rtrim(self::SOURCE.'/'.$pattern, '/'), \GLOB_ONLYDIR) as $folder) {
            /** @var \SplFileInfo $file */
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator((string) $folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
                // Les copies « nom 2.php » d'iCloud ne sont pas dans le dépôt.
                if ('php' !== $file->getExtension() || 1 === preg_match('/ \d+\.php$/', $file->getFilename())) {
                    continue;
                }
                /** @var class-string $class */
                $class = 'App\\'.strtr(substr($file->getPathname(), \strlen(self::SOURCE) + 1, -4), '/', '\\');
                $classes[$class] = $file->getPathname();
            }
        }

        return $classes;
    }
}
