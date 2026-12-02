<?php
declare(strict_types=1);

namespace App\Presentation\Student;

use App\Model\ExamFacade;
use App\Presentation\BasePresenter;
use DateTimeImmutable;
use DomainException;

final class StudentPresenter extends BasePresenter
{
    public function __construct(
        private ExamFacade $examFacade,
    ) {
        parent::__construct();
    }

    protected function startup(): void
    {
        parent::startup();
        if (!$this->getUser()->isInRole('student')) {
            $this->error('Tato sekce je dostupná pouze studentům.', 403);
        }
    }

    public function renderSubjects(): void
    {
        $this->template->subjects = $this->examFacade->getStudentSubjects((string) $this->getUser()->getId());
    }

    public function renderTerms(): void
    {
        $this->template->terms = $this->examFacade->getStudentTerms((string) $this->getUser()->getId());
        $this->template->now = new DateTimeImmutable();
    }

    public function handleRegister(int $idTerminu): void
    {
        try {
            $this->examFacade->registerStudent($idTerminu, (string) $this->getUser()->getId());
            $this->flashMessage('Byl/a jste úspěšně přihlášen/a na termín.', 'success');
        } catch (DomainException $e) {
            $this->flashMessage($e->getMessage(), 'danger');
        }
        $this->redirect('this');
    }

    public function handleUnregister(int $idTerminu): void
    {
        try {
            $this->examFacade->unregisterStudent($idTerminu, (string) $this->getUser()->getId());
            $this->flashMessage('Byl/a jste odhlášen/a z termínu.', 'info');
        } catch (DomainException $e) {
            $this->flashMessage($e->getMessage(), 'danger');
        }
        $this->redirect('this');
    }
}