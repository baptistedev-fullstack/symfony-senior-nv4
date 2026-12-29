<?php

namespace App\Infrastructure\Web;

use App\Application\PlaceOrder;
use App\Domain\OrderLine;
use App\Domain\Refusal\InvalidQuantity;
use App\Domain\Refusal\NothingToOrder;
use App\Domain\Refusal\Refusal;
use App\Domain\Shop;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Le formulaire de commande. Un envoi réussi mène à la page de la commande ; un envoi refusé réaffiche ce qui a été tapé,
 * sauf s'il vient peut-être d'un autre site.
 */
final class ShopController extends AbstractController
{
    private const UNVERIFIED = 'Cet envoi n’a pas pu être vérifié : rien n’est commandé. Envoyez de nouveau le formulaire depuis cette page.';
    private const STALE_PAGE = 'Cette page n’est plus à jour. Envoyez de nouveau le formulaire.';
    private const BAD_EMAIL = 'Saisissez une seule adresse email, de la forme nom@exemple.fr.';

    /** La forme de l'identifiant que le formulaire reçoit : un UUID v4. */
    private const FORM_ID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

    private const EMAIL_LENGTH = 254;

    public function __construct(private readonly PlaceOrder $placeOrder)
    {
    }

    #[Route('/', name: 'app_shop', methods: ['GET'])]
    public function show(): Response
    {
        return $this->page();
    }

    #[Route('/commander', name: 'app_order_place', methods: ['POST'])]
    public function place(Request $request): Response
    {
        // Rien de l'envoi n'est lu ni réaffiché avant ce contrôle. Un autre site aurait choisi les articles et l'email,
        // que la personne n'aurait plus qu'à confirmer, et le « form_id », avec lequel il retrouverait sa commande.
        if (!$this->isCsrfTokenValid('submit', PostedForm::field($request, '_token'))) {
            return $this->page(errors: ['form' => self::UNVERIFIED]);
        }

        $quantities = $request->request->all()['quantities'] ?? [];
        $quantities = \is_array($quantities) ? $quantities : [];
        // Les espaces d'un copier-coller, pas les retours à la ligne : ceux-là refusent l'adresse.
        $email = trim(PostedForm::field($request, 'email'), " \t");
        // Un refus garde l'identifiant du formulaire : après un retour arrière, l'envoi corrigé retrouve la commande passée.
        $formId = PostedForm::field($request, 'form_id');
        $formId = 1 === preg_match(self::FORM_ID, $formId) ? $formId : null;
        if (null === $formId) {
            return $this->page(null, $quantities, $email, ['form' => self::STALE_PAGE]);
        }
        if (!self::isEmail($email)) {
            return $this->page($formId, $quantities, $email, ['email' => self::BAD_EMAIL]);
        }

        try {
            $order = ($this->placeOrder)($formId, array_map(self::asNumber(...), $quantities), $email);
        } catch (Refusal $refusal) {
            return $this->page($formId, $quantities, $email, ['quantities' => RefusalMessages::for($refusal)], self::fieldsToCorrect($refusal, $quantities));
        }

        return $this->redirectToRoute('app_order', ['reference' => $order->reference], Response::HTTP_SEE_OTHER);
    }

    /**
     * Ni le nom ni les guillemets : une seule adresse, telle qu'on la tape. filter_var() refuse déjà au-delà de 254
     * octets ; la borne est écrite ici pour ne pas en dépendre.
     */
    private static function isEmail(string $email): bool
    {
        return \strlen($email) <= self::EMAIL_LENGTH
            && !str_contains($email, '"')
            && false !== filter_var($email, \FILTER_VALIDATE_EMAIL);
    }

    /**
     * Un champ vide vaut zéro. Ce qui n'est pas un petit nombre reste tel quel : le métier le refuse.
     */
    private static function asNumber(mixed $typed): mixed
    {
        if ('' === $typed) {
            return 0;
        }

        return \is_string($typed) && 1 === preg_match('/^\d{1,2}$/D', $typed) ? (int) $typed : $typed;
    }

    /**
     * @param array<array-key, mixed> $quantities
     *
     * @return list<string> les références des champs à corriger
     */
    private static function fieldsToCorrect(Refusal $refusal, array $quantities): array
    {
        $refs = array_column(Shop::products(), 'ref');

        return array_values(match ($refusal::class) {
            NothingToOrder::class => $refs,
            InvalidQuantity::class => array_filter($refs, static fn (string $ref): bool => !\in_array(self::asNumber($quantities[$ref] ?? ''), range(0, OrderLine::MAX_QUANTITY), true)),
            default => [],
        });
    }

    /**
     * La page n'est pas en « no-store » : au retour arrière, le navigateur remontre le même formulaire, avec le même
     * identifiant, et un nouveau clic mène à la commande déjà passée.
     *
     * @param ?string                                                   $formId     celui à garder, sinon un nouveau
     * @param array<array-key, mixed>                                   $quantities ce qui a été tapé
     * @param array{form?: string, email?: string, quantities?: string} $errors
     * @param list<string>                                              $invalid
     */
    private function page(?string $formId = null, array $quantities = [], string $email = '', array $errors = [], array $invalid = []): Response
    {
        // Twig refuse ce qui n'est pas de l'UTF-8.
        $typed = array_map(static fn (mixed $value): string => \is_string($value) ? mb_scrub($value) : '', $quantities);

        return $this->render('shop.html.twig', [
            'products' => Shop::products(),
            'form_id' => $formId ?? Uuid::v4()->toRfc4122(),
            'quantities' => $typed,
            'email' => mb_scrub($email),
            'errors' => $errors,
            'invalid' => $invalid,
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
