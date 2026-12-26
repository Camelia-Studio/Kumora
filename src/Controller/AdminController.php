<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Form\UserAdminType;
use App\Repository\UserActionRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
class AdminController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordEncoder,
        private readonly UserRepository $userRepository,
        private readonly UserActionRepository $userActionRepository
    ) {
    }

    #[Route('/admin/', name: 'app_admin_index')]
    public function index(): Response
    {
        // Récupération des statistiques pour les graphiques
        $globalActionStats = $this->userActionRepository->getGlobalActionTypeStats();
        $actionsByDay = $this->userActionRepository->getActionsByDay(30);
        $mostActiveUsers = $this->userActionRepository->getMostActiveUsers(5);
        $totalActions = $this->userActionRepository->getTotalActions();
        $totalUsers = $this->userRepository->count([]);

        $actionTypeLabels = [
            'folder_create' => 'Création de dossier',
            'file_upload' => 'Téléversement de fichier',
            'file_move' => 'Déplacement de fichier',
            'file_rename' => 'Renommage de fichier',
            'file_delete' => 'Suppression de fichier',
            'folder_delete' => 'Suppression de dossier',
            'folder_rename' => 'Renommage de dossier',
            'folder_move' => 'Déplacement de dossier',
            'permission_change' => 'Changement de permissions',
        ];
        $translatedLabels = array_map(
            static fn (string $key) => $actionTypeLabels[$key] ?? $key,
            array_keys($globalActionStats)
        );

        // Le dessin des graphiques est dans assets/controllers/chart_controller.js
        return $this->render('admin/index.html.twig', [
            'actions_by_type' => ['labels' => $translatedLabels, 'data' => array_values($globalActionStats)],
            'actions_by_day' => ['labels' => array_keys($actionsByDay), 'data' => array_values($actionsByDay)],
            'actions_by_user' => [
                'labels' => array_map(static fn ($user) => $user['fullname'], $mostActiveUsers),
                'data' => array_map(static fn ($user) => $user['actionCount'], $mostActiveUsers),
            ],
            'total_actions' => $totalActions,
            'total_users' => $totalUsers,
        ]);
    }

    #[Route('/admin/users', name: 'app_admin_user_index')]
    public function indexUsers(): Response
    {
        $users = $this->userRepository->findAll();
        return $this->render('admin/user_index.html.twig', [
            'users' => $users,
        ]);
    }

    #[Route('/admin/users/create', name: 'app_admin_user_create')]
    #[Route('/admin/users/edit/{user}', name: 'app_admin_user_edit')]
    public function editUsers(#[MapEntity(id: 'user')] ?User $user, Request $request): Response
    {
        $isNew = false;
        if (!$user instanceof \App\Entity\User) {
            $user = new User();
            $isNew = true;
        }

        $form = $this->createForm(UserAdminType::class, $user);

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $role = $form->get('role')->getData();
            $user->setRoles([$role]);

            if ($form->has('plainPassword')) {
                $plainPassword = $form->get('plainPassword')->getData();
                $user->setPassword($this->passwordEncoder->hashPassword($user, $plainPassword));
            }

            $this->entityManager->persist($user);
            $this->entityManager->flush();

            $this->addFlash('success', 'L\'utilisateur a bien été enregistré !');
            return $this->redirectToRoute('app_admin_user_index');
        }

        return $this->render('admin/user_edit.html.twig', [
            'form' => $form->createView(),
            'user' => $user,
            'isNew' => $isNew,
        ]);
    }

    #[Route('/admin/users/delete/{user}', name: 'app_admin_user_delete', methods: ['POST'])]
    public function deleteUser(Request $request, #[MapEntity(id: 'user')] User $user): Response
    {
        if (!$this->isCsrfTokenValid('delete', $request->request->getString('_token'))) {
            $this->addFlash('error', 'Action non autorisée.');

            return $this->redirectToRoute('app_admin_user_index');
        }

        $this->entityManager->remove($user);
        $this->entityManager->flush();

        $this->addFlash('success', 'L\'utilisateur a bien été supprimé !');
        return $this->redirectToRoute('app_admin_user_index');
    }
}
