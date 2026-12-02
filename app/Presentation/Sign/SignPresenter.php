<?php
declare(strict_types=1);

namespace App\Presentation\Sign;

use Nette\Application\Attributes\Persistent;
use Nette\Application\UI\Form;
use Nette\Application\UI\Presenter;
use Nette\Security\AuthenticationException;
use stdClass;

final class SignPresenter extends Presenter
{
    #[Persistent]
    public string $backlink = '';

    public function actionIn(): void
    {
        if ($this->getUser()->isLoggedIn()) {
            $this->redirectByRole();
        }
    }

    protected function createComponentSignInForm(): Form
    {
        $form = new Form;
        $form->addText('username', 'Kód uživatele (pedagoga / studenta):')
            ->setRequired('Zadejte prosím svůj přihlašovací kód.');
        $form->addPassword('password', 'Heslo:')
            ->setRequired('Zadejte prosím heslo.');
        $form->addSubmit('send', 'Přihlásit se');

        $form->onSuccess[] = function (Form $form, stdClass $data): void {
            try {
                $this->getUser()->login($data->username, $data->password);
                $this->restoreRequest($this->backlink);
                $this->redirectByRole();
            } catch (AuthenticationException $e) {
                $form->addError($e->getMessage());
            }
        };

        return $form;
    }

    public function actionOut(): void
    {
        $this->getUser()->logout(true);
        $this->flashMessage('Byl/a jste úspěšně odhlášen/a.', 'info');
        $this->redirect('Sign:in');
    }

    private function redirectByRole(): never
    {
        if ($this->getUser()->isInRole('pedagog')) {
            $this->redirect('Pedagog:subjects');
        }
        $this->redirect('Student:subjects');
    }
}