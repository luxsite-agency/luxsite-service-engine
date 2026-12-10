<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Form;

use App\ServiceSite\ExtraMediaStorage;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Файл чи зображення додаткового поля: значення — рядок (шлях `/media/service_extra/…` або URL). У формі: поточний шлях
 * (можна вписати свій), завантаження нового файлу, «Видалити». Новий файл заміняє шлях, старий файл із теки
 * додаткових полів видаляється.
 */
final class ExtraMediaType extends AbstractType
{
    public function __construct(private readonly ExtraMediaStorage $storage)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $imageOnly = (bool) $options['image_only'];
        $builder
            ->add('path', TextType::class, ['required' => false, 'label' => 'Шлях або URL', 'attr' => ['placeholder' => '/media/… або https://…']])
            ->add('file', FileType::class, ['required' => false, 'label' => $imageOnly ? 'Завантажити зображення' : 'Завантажити файл', 'attr' => ['accept' => $imageOnly ? 'image/jpeg,image/png,image/gif,image/webp,image/avif' : '']])
            ->add('remove', CheckboxType::class, ['required' => false, 'label' => 'Видалити']);

        $storage = $this->storage;
        $builder->addModelTransformer(new CallbackTransformer(
            static fn (mixed $path): array => ['path' => \is_string($path) ? $path : null, 'file' => null, 'remove' => false],
            static function (mixed $data) use ($storage, $imageOnly): ?string {
                $data = \is_array($data) ? $data : [];
                $old = isset($data['path']) && \is_string($data['path']) && trim($data['path']) !== '' ? trim($data['path']) : null;
                if (!empty($data['remove'])) {
                    $storage->remove($old);

                    return null;
                }
                $file = $data['file'] ?? null;
                if ($file instanceof UploadedFile) {
                    try {
                        $new = $storage->store($file, $imageOnly);
                    } catch (\InvalidArgumentException $e) {
                        throw new TransformationFailedException($e->getMessage(), 0, $e, $e->getMessage());
                    }
                    $storage->remove($old);

                    return $new;
                }

                return $old;
            },
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['image_only' => true, 'required' => false, 'compound' => true]);
        $resolver->setAllowedTypes('image_only', 'bool');
    }
}
