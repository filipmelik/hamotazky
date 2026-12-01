<?php
declare (strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Serves images the question database refers to (e.g. images in rich explanations), downloaded by
 * bin/sync-questions.php into filestorage/images
 */
class QuestionImageController extends AbstractController
{

    // same names bin/sync-questions.php accepts from the admin, so no path can leave the images directory
    const FILE_NAME_PATTERN = '[A-Za-z0-9][A-Za-z0-9._-]*\.(png|jpe?g|gif|webp|svg)';

    // explanation images are named after their content, so they never change
    const CONTENT_NAMED_PATTERN = '~^explanation-[0-9a-f]{16}\.[a-z]+$~';

    const CONTENT_TYPES = [
      'png'  => 'image/png',
      'jpg'  => 'image/jpeg',
      'jpeg' => 'image/jpeg',
      'gif'  => 'image/gif',
      'webp' => 'image/webp',
      'svg'  => 'image/svg+xml',
    ];

    public function __construct(
      #[Autowire('%kernel.project_dir%/filestorage/images')]
      private string $imagesDir,
    ) {
    }

    #[Route('/question-images/{fileName}', name: 'question-image', requirements: ['fileName' => self::FILE_NAME_PATTERN], methods: ['GET', 'HEAD'])]
    public function image(string $fileName): Response
    {
      $filePath = $this->imagesDir . '/' . $fileName;
      if (!is_file($filePath)) {
        throw $this->createNotFoundException("Image '{$fileName}' does not exist.");
      }

      $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

      $response = new BinaryFileResponse($filePath, Response::HTTP_OK, [], true, ResponseHeaderBag::DISPOSITION_INLINE);
      $response->headers->set('Content-Type', self::CONTENT_TYPES[$extension]);
      $response->headers->set('X-Content-Type-Options', 'nosniff');

      if ($extension === 'svg') {
        // an SVG opened directly is a document: never let it run scripts or load anything
        $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox");
      }

      if (preg_match(self::CONTENT_NAMED_PATTERN, $fileName) === 1) {
        $response->setPublic();
        $response->setMaxAge(31536000);
        $response->setImmutable();
      } else {
        // other images can be replaced in the admin under the same name
        $response->setPublic();
        $response->setMaxAge(3600);
      }

      return $response;
    }

}
