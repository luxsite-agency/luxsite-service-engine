<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Validator;

use App\Entity\ServicePage;
use App\Repository\ServicePageRepository;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class PageDepthValidator extends ConstraintValidator
{
    public function __construct(private readonly ServicePageRepository $pages)
    {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof PageDepth || !$value instanceof ServicePage) {
            throw new UnexpectedTypeException($constraint, PageDepth::class);
        }
        $level = 1;
        for ($p = $value->getParent(); $p !== null; $p = $p->getParent()) {
            // сама собі батько — окреме повідомлення (ServicePage::validateParent)
            if ($p === $value) {
                if ($value->getParent() !== $value) {
                    $this->fail('Батьком не може бути дочірня сторінка цієї ж сторінки.');
                }

                return;
            }
            if (++$level > ServicePage::MAX_DEPTH) {
                $this->fail(sprintf('Адреса сторінки — не більше %d сегментів: обраний батько вже на останньому рівні.', ServicePage::MAX_DEPTH));

                return;
            }
        }
        if ($level > 1 && $value->getId() !== null && $level + $this->pages->subtreeHeight($value) > ServicePage::MAX_DEPTH) {
            $this->fail(sprintf('У цієї сторінки є дочірні: під обраним батьком їхні адреси були б довші за %d сегменти.', ServicePage::MAX_DEPTH));
        }
    }

    private function fail(string $message): void
    {
        $this->context->buildViolation($message)->atPath('parent')->addViolation();
    }
}
