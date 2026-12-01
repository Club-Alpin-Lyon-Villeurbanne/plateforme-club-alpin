<?php

namespace App\Helper;

use App\Entity\Commission;
use App\Entity\Evt;
use App\Service\ParticipantService;
use App\Validator\SansLienWhatsApp;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\Length;

class EventFormHelper
{
    public function __construct(protected ParticipantService $participantService)
    {
    }

    public function encadrementFields(FormBuilderInterface $builder, ?Commission $commission = null, ?Evt $event = null): FormBuilderInterface
    {
        $this->participantService->buildManagersLists($commission, $event);

        $builder
            ->add('encadrants', ChoiceType::class, [
                'label' => false,
                'choices' => array_flip($this->participantService->getEncadrants()),
                'data' => $this->participantService->getCurrentEncadrants(),
                'mapped' => false,
                'multiple' => true,
                'expanded' => true,
                'required' => false,
            ])
            ->add('coencadrants', ChoiceType::class, [
                'label' => false,
                'choices' => array_flip($this->participantService->getCoencadrants()),
                'data' => $this->participantService->getCurrentCoencadrants(),
                'mapped' => false,
                'multiple' => true,
                'expanded' => true,
                'required' => false,
            ])
            ->add('initiateurs', ChoiceType::class, [
                'label' => false,
                'choices' => array_flip($this->participantService->getInitiateurs()),
                'data' => $this->participantService->getCurrentInitiateurs(),
                'mapped' => false,
                'multiple' => true,
                'expanded' => true,
                'required' => false,
            ])
            ->add('benevoles', ChoiceType::class, [
                'label' => false,
                'choices' => array_flip($this->participantService->getBenevoles()),
                'data' => $this->participantService->getCurrentBenevoles(),
                'mapped' => false,
                'multiple' => true,
                'expanded' => true,
                'required' => false,
            ])
        ;

        return $builder;
    }

    public function specificMandatoryFields(FormBuilderInterface $builder, ?Commission $commission, ?Evt $event = null): FormBuilderInterface
    {
        $mandatoryFields = [];
        if ($commission instanceof Commission) {
            $mandatoryFields = $commission->getMandatoryFields();
        }

        $difficulteRequired = false;
        $deniveleRequired = false;
        $distanceRequired = false;
        if (\in_array('difficulte', $mandatoryFields, true)) {
            $difficulteRequired = true;
        }
        if (\in_array('denivele', $mandatoryFields, true)) {
            $deniveleRequired = true;
        }
        if (\in_array('distance', $mandatoryFields, true)) {
            $distanceRequired = true;
        }

        $builder
            ->add('difficulte', TextType::class, [
                'label' => 'Difficulté, niveau',
                'required' => $difficulteRequired,
                'data' => $event?->getDifficulte(),
                'attr' => [
                    'placeholder' => 'ex : PD, 5d+, exposé, ...',
                    'maxlength' => 50,
                    'class' => 'type2',
                ],
                'constraints' => [
                    new Length([
                        'max' => 50,
                    ]),
                    $this->sansLienWhatsApp(),
                ],
            ])
            ->add('distance', TextType::class, [
                'label' => 'Distance',
                'required' => $distanceRequired,
                'data' => $event?->getDistance(),
                'attr' => [
                    'placeholder' => 'ex : 13.50',
                    'maxlength' => 50,
                    'class' => 'type2',
                ],
                'help' => 'km',
                'help_attr' => [
                    'class' => 'mini',
                ],
                'constraints' => [
                    new Length([
                        'max' => 50,
                    ]),
                    $this->sansLienWhatsApp(),
                ],
            ])
            ->add('denivele', TextType::class, [
                'label' => 'Dénivelé positif',
                'required' => $deniveleRequired,
                'data' => $event?->getDenivele(),
                'attr' => [
                    'placeholder' => 'ex : 1200',
                    'maxlength' => 50,
                    'class' => 'type2',
                ],
                'help' => 'm',
                'help_attr' => [
                    'class' => 'mini',
                ],
                'constraints' => [
                    new Length([
                        'max' => 50,
                    ]),
                    $this->sansLienWhatsApp(),
                ],
            ])
        ;

        return $builder;
    }

    /**
     * Ces champs sont affichés aux visiteurs non connectés : le lien d'un groupe WhatsApp
     * va dans les « Détails pratiques », réservés aux adhérents connectés.
     */
    public function sansLienWhatsApp(): SansLienWhatsApp
    {
        return new SansLienWhatsApp(
            message: 'Les liens WhatsApp sont interdits ici, car cette partie de la sortie est visible sans connexion. Mettez le lien dans les « Détails pratiques », réservés aux adhérents connectés.',
        );
    }
}
