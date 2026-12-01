<?php
declare (strict_types=1);

namespace App\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class QuestionImageControllerTest extends WebTestCase
{

    const TEST_IMAGE = 'explanation-0123456789abcdef.svg';

    private KernelBrowser $client;
    private string $imagesDir;
    private bool $createdImagesDir = false;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->imagesDir = static::getContainer()->getParameter('kernel.project_dir') . '/filestorage/images';
        if (!is_dir($this->imagesDir)) {
            mkdir($this->imagesDir, 0755, true);
            $this->createdImagesDir = true;
        }
        file_put_contents($this->imagesDir . '/' . self::TEST_IMAGE, '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>');
    }

    protected function tearDown(): void
    {
        @unlink($this->imagesDir . '/' . self::TEST_IMAGE);
        if ($this->createdImagesDir) {
            @rmdir($this->imagesDir);
        }
        parent::tearDown();
    }

    public function testServesExplanationImageWithSafeHeaders(): void
    {
        // when
        $this->client->request('GET', '/question-images/' . self::TEST_IMAGE);

        // then
        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('content-type', 'image/svg+xml');
        $this->assertResponseHeaderSame('x-content-type-options', 'nosniff');
        $this->assertStringContainsString('sandbox', $this->client->getResponse()->headers->get('content-security-policy'));
        $this->assertStringContainsString('immutable', $this->client->getResponse()->headers->get('cache-control'));
    }

    #[DataProvider('unavailableImagesProvider')]
    public function testUnavailableImageReturns404(string $uri): void
    {
        // when
        $this->client->request('GET', $uri);

        // then
        $this->assertResponseStatusCodeSame(404);
    }

    public static function unavailableImagesProvider(): iterable
    {
        yield 'missing image' => ['/question-images/explanation-ffffffffffffffff.png'];
        yield 'not an image' => ['/question-images/hamtest.sqlite3'];
        yield 'path traversal' => ['/question-images/..%2Fhamtest.sqlite3'];
        yield 'hidden file' => ['/question-images/.htaccess.png'];
    }

}
