<?php
declare(strict_types=1);

namespace Amtgard\IdP\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Twig\Environment as TwigEnvironment;

class PolicyController
{
    private TwigEnvironment $twig;

    public function __construct(TwigEnvironment $twig)
    {
        $this->twig = $twig;
    }

    /**
     * Display the privacy policy.
     */
    public function privacyPolicy(Request $request, Response $response): Response
    {
        $response->getBody()->write($this->twig->render('privacy-policy.twig', []));
        return $response;
    }

    /**
     * Display the data deletion instructions.
     */
    public function dataDeletion(Request $request, Response $response): Response
    {
        $response->getBody()->write($this->twig->render('data-deletion.twig', []));
        return $response;
    }

    /**
     * Display the terms of service.
     */
    public function termsOfService(Request $request, Response $response): Response
    {
        $response->getBody()->write($this->twig->render('terms-of-service.twig', []));
        return $response;
    }
}
