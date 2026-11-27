<?php

namespace App\Form;

use App\Data\VeeamLizenzen;
use App\Dto\OnboardingDaten;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CountryType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class OnboardingType extends AbstractType
{
    /** Hetzner Storage Box Produkte – Stand bitte gegen aktuelles Hetzner-Angebot prüfen */
    public const BOX_GROESSEN = [
        'BX11 – 1 TB' => 'BX11',
        'BX21 – 5 TB' => 'BX21',
        'BX31 – 10 TB' => 'BX31',
        'BX41 – 20 TB' => 'BX41',
    ];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $editionen = array_keys(VeeamLizenzen::EDITIONEN);

        $builder
            ->add('firma', TextType::class, [
                'label' => 'Firma',
                'attr' => ['data-kuerzel-target' => 'firma', 'data-action' => 'input->kuerzel#firmaGeaendert'],
            ])
            ->add('land', CountryType::class, [
                'label' => 'Land',
                'preferred_choices' => ['CH', 'DE', 'AT', 'LI'],
                'placeholder' => 'Bitte wählen',
            ])
            ->add('kuerzel', TextType::class, [
                'label' => 'Kürzel',
                'help' => 'Kürzel aus der Kundendoku (Tanss) übernehmen, 3–4 Zeichen (wie in den Gerätenamen, z. B. PDH-SRV-DC01). Der Vorschlag aus dem Firmennamen ist nur eine Hilfe. Box-Name: STBX-KÜRZEL-BOXNUMMER.',
                'attr' => [
                    'maxlength' => 4, 'minlength' => 3, 'autocomplete' => 'off', 'class' => 'uppercase',
                    'data-kuerzel-target' => 'kuerzel', 'data-action' => 'input->kuerzel#kuerzelGeaendert',
                ],
            ])
            ->add('boxGroesse', ChoiceType::class, [
                'label' => 'Box-Grösse',
                'choices' => self::BOX_GROESSEN,
                'placeholder' => 'Bitte wählen',
            ])
            ->add('edition', ChoiceType::class, [
                'label' => 'Lizenz (Edition)',
                'choices' => array_combine($editionen, $editionen),
                'placeholder' => 'Bitte wählen',
                'attr' => ['data-punkte-target' => 'edition', 'data-action' => 'punkte#berechne'],
            ]);

        foreach (['anzahlVm' => 'vm', 'anzahlServer' => 'server', 'anzahlWorkstation' => 'workstation'] as $feld => $typ) {
            $builder->add($feld, IntegerType::class, [
                'label' => VeeamLizenzen::TYPEN[$typ],
                'empty_data' => '0',
                'attr' => ['min' => 0, 'data-punkte-target' => 'anzahl', 'data-typ' => $typ, 'data-action' => 'punkte#berechne'],
            ]);
        }

        // Kürzel immer in Grossbuchstaben und ohne Leerzeichen übernehmen
        $builder->get('kuerzel')->addModelTransformer(new CallbackTransformer(
            fn (?string $wert) => $wert,
            fn (?string $wert) => null === $wert ? null : strtoupper(trim($wert)),
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => OnboardingDaten::class,
        ]);
    }
}
