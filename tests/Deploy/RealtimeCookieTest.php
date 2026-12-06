<?php

declare(strict_types=1);

namespace App\Tests\Deploy;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Le cookie d'abonnement du temps réel doit marcher en HTTPS comme en HTTP : le préfixe « __Secure- » est refusé par les
 * navigateurs hors HTTPS, donc le nom suit le schéma de l'adresse publique, sans réglage à la main.
 */
final class RealtimeCookieTest extends TestCase
{
    private static function path(string $relative): string
    {
        return \dirname(__DIR__, 2).'/'.$relative;
    }

    private static function cookieFor(string $publicUrl): string
    {
        $process = new Process(['sh', self::path('docker/prod/realtime-cookie.sh'), $publicUrl]);
        $process->mustRun();

        return trim($process->getOutput());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function urls(): iterable
    {
        yield 'https' => ['https://db.example.test', '__Secure-mercure_access_token'];
        yield 'http' => ['http://db.example.test', 'mercure_access_token'];
        yield 'http avec port' => ['http://10.0.0.5:8090', 'mercure_access_token'];
        yield 'majuscules' => ['HTTP://db.example.test', 'mercure_access_token'];
        yield 'vide : le plus sûr' => ['', '__Secure-mercure_access_token'];
        yield 'schéma inconnu : le plus sûr' => ['ftp://db.example.test', '__Secure-mercure_access_token'];
        yield 'http dans le nom, pas en tête' => ['https://http.example.test', '__Secure-mercure_access_token'];
    }

    #[DataProvider('urls')]
    public function testTheCookieNameFollowsTheSchemeOfThePublicAddress(string $publicUrl, string $expected): void
    {
        self::assertSame($expected, self::cookieFor($publicUrl));
    }

    public function testTheEntrypointExportsItBeforeWarmingTheCacheAndStartingTheHub(): void
    {
        $entrypoint = (string) file_get_contents(self::path('docker/prod/entrypoint.sh'));

        $export = strpos($entrypoint, 'MERCURE_COOKIE_NAME');
        self::assertNotFalse($export, 'le point d\'entrée fixe MERCURE_COOKIE_NAME');
        self::assertLessThan((int) strpos($entrypoint, 'cache:warmup'), $export);
    }

    public function testTheImageCarriesTheScript(): void
    {
        self::assertStringContainsString('docker/prod/realtime-cookie.sh', (string) file_get_contents(self::path('docker/prod/Dockerfile')));
    }

    public function testTheSchemeOfTheInstallationIsConfigurableAndHttpsByDefault(): void
    {
        $compose = (string) file_get_contents(self::path('compose.prod.yaml'));

        self::assertStringContainsString('TERRILDB_PUBLIC_URL: ${TERRILDB_PUBLIC_SCHEME:-https}://${TERRILDB_DOMAIN:?}', $compose);
    }

    public function testTheDeploymentRefusesAnyOtherScheme(): void
    {
        $deploy = (string) file_get_contents(self::path('docker/prod/deploy.sh'));

        self::assertStringContainsString('TERRILDB_PUBLIC_SCHEME', $deploy);
        self::assertMatchesRegularExpression('/TERRILDB_PUBLIC_SCHEME[^\n]*invalide/u', $deploy);
    }
}
