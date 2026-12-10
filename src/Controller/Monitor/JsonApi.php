<?php

namespace App\Controller\Monitor;

use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/** JSON helpers of the monitor API: request body, form errors in Portuguese, error responses. */
trait JsonApi
{
    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        if ('' === $request->getContent()) {
            return [];
        }
        try {
            $data = json_decode($request->getContent(), true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BadRequestHttpException('JSON inválido.');
        }
        if (!is_array($data)) {
            throw new BadRequestHttpException('Envie um objeto JSON.');
        }

        return $data;
    }

    /** @return array<string, list<string>> field => messages ('' = whole form) */
    private function formErrors(FormInterface $form): array
    {
        $errors = [];
        foreach ($form->getErrors(true) as $error) {
            $origin = $error->getOrigin();
            $field = $origin && $origin !== $form ? $origin->getName() : '';
            $errors[$field][] = $error->getMessage();
        }

        return $errors;
    }

    /** @param array<string, list<string>>|string $errors */
    private function invalid(array|string $errors, int $status = 422): JsonResponse
    {
        return new JsonResponse(['errors' => is_string($errors) ? ['' => [$errors]] : $errors], $status);
    }
}
