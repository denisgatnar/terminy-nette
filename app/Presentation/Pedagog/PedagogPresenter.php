<?php
declare(strict_types=1);

namespace App\Presentation\Pedagog;

use App\Model\ExamFacade;
use App\Presentation\BasePresenter;
use DateTimeImmutable;
use DomainException;
use Nette\Application\UI\Form;
use stdClass;

final class PedagogPresenter extends BasePresenter
{
    private ?int $editingTermId = null;

    public function __construct(
        private ExamFacade $examFacade,
    ) {
        parent::__construct();
    }

    protected function startup(): void
    {
        parent::startup();
        if (!$this->getUser()->isInRole('pedagog')) {
            $this->error('Tato sekce je dostupná pouze pedagogům.', 403);
        }
    }

    public function renderSubjects(): void
    {
        $this->template->subjects = $this->examFacade->getTeacherSubjects((string) $this->getUser()->getId());
    }

    public function renderTerms(): void
    {
        $this->template->terms = $this->examFacade->getTeacherTerms((string) $this->getUser()->getId());
        $this->template->now = new DateTimeImmutable();
    }

    public function actionCreateTerm(): void
    {
        $this->setView('termForm');
        $this->template->pageTitle = 'Vypsat nový termín';
    }

    public function actionEditTerm(int $id): void
    {
        $term = $this->examFacade->getTeacherTermById($id, (string) $this->getUser()->getId());
        if ($term === null) {
            $this->error('Termín nebyl nalezen nebo k němu nemáte oprávnění.');
        }

        $this->editingTermId = $id;
        $this->setView('termForm');
        $this->template->pageTitle = 'Upravit termín #' . $id;

        /** @var Form $form */
        $form = $this->getComponent('termForm');
        $form->setDefaults([
            'zkratka_predmetu' => $term->zkratka_predmetu,
            'zkratka_mistnosti' => $term->zkratka_mistnosti,
            'datum_cas' => $term->datum_cas->format('Y-m-d\TH:i'),
            'max_pocet_prihlasenych' => $term->max_pocet_prihlasenych,
            'poznamka' => $term->poznamka,
        ]);
    }

    public function handleDeleteTerm(int $id): void
    {
        try {
            $this->examFacade->deleteTerm($id, (string) $this->getUser()->getId());
            $this->flashMessage('Termín byl úspěšně smazán.', 'success');
        } catch (DomainException $e) {
            $this->flashMessage($e->getMessage(), 'danger');
        }
        $this->redirect('this');
    }

    protected function createComponentTermForm(): Form
    {
        $kodPedagoga = (string) $this->getUser()->getId();

        $form = new Form;
        $form->addSelect('zkratka_predmetu', 'Předmět:', $this->examFacade->getTeacherSubjectPairs($kodPedagoga))
            ->setPrompt('– Vyberte předmět –')
            ->setRequired('Vyberte předmět.');

        $form->addSelect('zkratka_mistnosti', 'Místnost:', $this->examFacade->getRoomPairs())
            ->setPrompt('– Vyberte místnost –')
            ->setRequired('Vyberte místnost.');

        $form->addText('datum_cas', 'Datum a čas:')
            ->setHtmlType('datetime-local')
            ->setHtmlAttribute('min', (new DateTimeImmutable('+1 minute'))->format('Y-m-d\TH:i'))
            ->setRequired('Zadejte datum a čas termínu.')
            ->addRule(function ($control): bool {
                try {
                    return new DateTimeImmutable((string) $control->getValue()) > new DateTimeImmutable();
                } catch (\Throwable) {
                    return false;
                }
            }, 'Termín musí být vypsán na datum a čas v budoucnosti.');

        $form->addInteger('max_pocet_prihlasenych', 'Max. počet přihlášených:')
            ->setRequired('Zadejte maximální kapacitu.')
            ->addRule($form::Min, 'Kapacita musí být alespoň 1.', 1);

        $form->addText('poznamka', 'Poznámka:')
            ->addRule($form::MaxLength, 'Poznámka může mít nejvýše 200 znaků.', 200);

        $form->addSubmit('save', 'Uložit termín');

        $form->onSuccess[] = function (Form $form, stdClass $data) use ($kodPedagoga): void {
            try {
                $datumCas = new DateTimeImmutable($data->datum_cas);
                if ($this->editingTermId !== null) {
                    $this->examFacade->updateTerm(
                        $this->editingTermId,
                        $kodPedagoga,
                        $data->zkratka_predmetu,
                        $data->zkratka_mistnosti,
                        $datumCas,
                        (int) $data->max_pocet_prihlasenych,
                        $data->poznamka,
                    );
                    $this->flashMessage('Termín byl upraven.', 'success');
                } else {
                    $this->examFacade->createTerm(
                        $kodPedagoga,
                        $data->zkratka_predmetu,
                        $data->zkratka_mistnosti,
                        $datumCas,
                        (int) $data->max_pocet_prihlasenych,
                        $data->poznamka,
                    );
                    $this->flashMessage('Nový termín byl vypsán.', 'success');
                }
                $this->redirect('terms');
            } catch (DomainException $e) {
                $form->addError($e->getMessage());
            }
        };

        return $form;
    }

    // --- Nepovinná funkčnost: hodnocení proběhlých termínů ---

    public function actionGrading(int $id): void
    {
        $term = $this->examFacade->getTeacherTermById($id, (string) $this->getUser()->getId());
        if ($term === null) {
            $this->error('Termín nebyl nalezen.');
        }
        if ($term->datum_cas > new DateTimeImmutable()) {
            $this->flashMessage('Hodnocení lze zadávat až po proběhnutí termínu.', 'warning');
            $this->redirect('terms');
        }

        $this->editingTermId = $id;
        $this->template->term = $term;
        $this->template->students = $this->examFacade->getEnrolledStudents($id);
    }

    protected function createComponentGradingForm(): Form
    {
        $form = new Form;
        $results = $this->examFacade->getResultPairs();
        $students = $this->examFacade->getEnrolledStudents((int) $this->getParameter('id'));

        $container = $form->addContainer('grades');
        foreach ($students as $student) {
            $container->addSelect(
                $student->kod_studenta,
                "{$student->prijmeni} {$student->jmeno} ({$student->kod_studenta})",
                $results,
            )
                ->setPrompt('– Nehodnoceno –')
                ->setDefaultValue($student->id_vysledku);
        }

        $form->addSubmit('save', 'Uložit hodnocení');
        $form->onSuccess[] = function (Form $form, array $values): void {
            try {
                $this->examFacade->saveGrades(
                    (int) $this->getParameter('id'),
                    (string) $this->getUser()->getId(),
                    $values['grades'] ?? [],
                );
                $this->flashMessage('Hodnocení bylo uloženo.', 'success');
                $this->redirect('this');
            } catch (DomainException $e) {
                $form->addError($e->getMessage());
            }
        };

        return $form;
    }
}