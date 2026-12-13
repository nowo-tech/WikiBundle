<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Nowo\WikiBundle\WikiBundle;
use Override;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

use function array_keys;

/**
 * 2.6 (`trash.filters`): the GET filter of the space trash — who deleted it and the page size. Flat query names
 * {@code deleted_by} and {@code per_page} (no CSRF: it only narrows a list), so the page, the sort and the filter
 * stay in bookmarks. The person is an opaque key of the space (never the stored user id).
 *
 * @extends AbstractType<array<string, mixed>>
 */
#[FormKitConfig('wiki')]
final class WikiTrashFilterType extends AbstractType
{
    use FormOptionsTrait;

    /** Rows per page the trash offers. */
    public const PER_PAGE = [10, 25, 50];

    /**
     * @param FormBuilderInterface<array<string, mixed>|null> $builder form builder
     * @param array<string, mixed> $options resolved options (`deleted_by_choices`)
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var array<string, string> $people */
        $people = $options['deleted_by_choices'];
        $builder->add('deleted_by', ChoiceType::class, [
            'required'                  => false,
            'label'                     => 'wiki.trash.filter.deleted_by',
            'placeholder'               => 'wiki.trash.filter.everyone',
            'choices'                   => array_keys($people),
            'choice_label'              => static fn (string $key): string => $people[$key] ?? $key,
            'choice_translation_domain' => false,
        ]);
        $builder->add('per_page', ChoiceType::class, [
            'required'                  => false,
            'label'                     => 'wiki.trash.filter.per_page',
            'placeholder'               => false,
            'choices'                   => self::PER_PAGE,
            'choice_label'              => static fn (int $size): string => (string) $size,
            'choice_translation_domain' => false,
        ]);
    }

    /**
     * @param OptionsResolver $resolver options resolver
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'method'             => 'GET',
            'csrf_protection'    => false,
            'allow_extra_fields' => true,
            'translation_domain' => WikiBundle::TRANSLATION_DOMAIN,
            'deleted_by_choices' => [],
        ]);
        $resolver->setAllowedTypes('deleted_by_choices', 'array');
    }

    /**
     * An empty block prefix: flat query names.
     */
    #[Override]
    public function getBlockPrefix(): string
    {
        return '';
    }
}
