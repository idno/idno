<?php

declare(strict_types=1);

// The Symfony bundles the kernel loads, in every environment. Idno uses FrameworkBundle for the container, routing and
// messenger, Monolog for logging, Doctrine for the database connection, Twig for templates and Security to learn who is
// making each request.
return [
    Symfony\Bundle\FrameworkBundle\FrameworkBundle::class => ['all' => true],
    Symfony\Bundle\MonologBundle\MonologBundle::class => ['all' => true],
    Doctrine\Bundle\DoctrineBundle\DoctrineBundle::class => ['all' => true],
    Symfony\Bundle\TwigBundle\TwigBundle::class => ['all' => true],
    Symfony\Bundle\SecurityBundle\SecurityBundle::class => ['all' => true],
];
