<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Nowo\WikiBundle\Dto\WikiTemplateFormData;
use Nowo\WikiBundle\WikiBundle;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * 2.19 (`templates.enabled`, REQ-TWIG-005): the new / edit form of a space template — title, optional icon (the page
 * icon field of `page_icon.form_field`), optional purpose, the Markdown body (a plain textarea: placeholders stay as
 * written) and, when editing, the version the form was opened on.
 *
 * @extends AbstractType<WikiTemplateFormData>
 */
#[FormKitConfig('wiki')]
final class WikiTemplateType extends AbstractType
{
    use FormOptionsTrait;

    /**
     * @param FormBuilderInterface<WikiTemplateFormData|null> $builder
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $this->withBuilder($builder, function () use ($options): void {
            $this->addTextField('title', [
                'label'      => 'wiki.template.form.title',
                'help'       => 'wiki.template.form.title_help',
                'empty_data' => '',
                'attr'       => ['autocomplete' => 'off', 'maxlength' => 255],
            ]);
            if ($options['icon_field'] === true) {
                /** @var class-string<WikiIconPickerType|WikiSpaceIconType> $iconType */
                $iconType = $options['icon_field_type'];
                /** @var array<string, mixed> $iconOptions */
                $iconOptions = $options['icon_field_options'];
                $this->addTypedField('icon', $iconType, ['label' => 'wiki.page.icon', 'help' => 'wiki.page.icon_help'] + $iconOptions);
            }
            $this->addTextField('purpose', [
                'label'    => 'wiki.template.form.purpose',
                'help'     => 'wiki.template.form.purpose_help',
                'required' => false,
                'attr'     => ['autocomplete' => 'off', 'maxlength' => 32, 'pattern' => '[a-z0-9][a-z0-9_\-]{0,31}', 'spellcheck' => 'false'],
            ]);
            $this->addTypedField('bodyMarkdown', TextareaType::class, [
                'label'      => 'wiki.template.form.body',
                'help'       => 'wiki.template.form.body_help',
                'required'   => false,
                'empty_data' => '',
                'attr'       => ['rows' => 20, 'spellcheck' => 'true', 'data-nowo-wiki-markdown' => '1'],
            ]);
            if ($options['edit'] === true) {
                $this->addTypedField('version', HiddenType::class, []);
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => WikiTemplateFormData::class,
            'translation_domain' => WikiBundle::TRANSLATION_DOMAIN,
            'edit'               => false,
            'icon_field'         => false,
            'icon_field_type'    => WikiSpaceIconType::class,
            'icon_field_options' => [],
        ]);
        $resolver->setAllowedTypes('edit', 'bool');
        $resolver->setAllowedTypes('icon_field', 'bool');
        $resolver->setAllowedValues('icon_field_type', [WikiSpaceIconType::class, WikiIconPickerType::class]);
        $resolver->setAllowedTypes('icon_field_options', 'array');
    }
}
