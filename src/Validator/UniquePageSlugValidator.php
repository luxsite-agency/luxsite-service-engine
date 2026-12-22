<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Validator;

use App\ServiceSite\Relations;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

final class UniquePageSlugValidator extends ConstraintValidator
{
    private const array LOCALES = ['uk' => 'Uk', 'ru' => 'Ru', 'en' => 'En', 'es' => 'Es'];

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof UniquePageSlug || !\is_object($value) || (string) $value->getSlugUk() === '') {
            return;
        }
        $mine = self::addresses($value);
        $q = $this->em->createQueryBuilder()->select('e')->from($value::class, 'e')
            ->where('e.slugUk IN (:s) OR e.slugRu IN (:s) OR e.slugEn IN (:s) OR e.slugEs IN (:s)')
            ->setParameter('s', array_values(array_unique($mine)));
        $reported = [];
        foreach ($q->getQuery()->getResult() as $other) {
            $city = $value->getCity();
            $theirCity = $other->getCity();
            if ($other === $value || (string) $other->getSlugUk() === '' || ($city !== null && $theirCity !== null && $city->getId() !== $theirCity->getId())) {
                continue;
            }
            foreach (self::addresses($other) as $lang => $slug) {
                if ($mine[$lang] !== $slug) {
                    continue;
                }
                // порожній слаг мови береться з uk — помилку показуємо там, де редактор це виправить
                $field = (string) $value->{'getSlug' . self::LOCALES[$lang]}() === '' ? 'slugUk' : 'slug' . self::LOCALES[$lang];
                if (!isset($reported[$field])) {
                    $reported[$field] = true;
                    $this->context->buildViolation($constraint->message)->atPath($field)
                        ->setParameter('{{ slug }}', $slug)->setParameter('{{ other }}', Relations::recordLabel($other))->addViolation();
                }
            }
        }
    }

    /** @return array<string, string> мова → слаг адреси */
    private static function addresses(object $record): array
    {
        $out = [];
        foreach (self::LOCALES as $lang => $suffix) {
            $out[$lang] = (string) $record->{'getSlug' . $suffix}() ?: (string) $record->getSlugUk();
        }

        return $out;
    }
}
