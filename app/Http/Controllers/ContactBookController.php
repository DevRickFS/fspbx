<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreContactBookRequest;
use App\Http\Requests\UpdateContactBookRequest;
use App\Models\Contact;
use App\Services\ContactBookService;
use App\Support\Localization\ValidationMessages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;

class ContactBookController extends Controller
{
    public function index()
    {
        if (! userCheckPermission('contact_view')) {
            return redirect('/');
        }

        return Inertia::render('Contacts', [
            'pagination' => [
                'per_page' => fspbx_pagination_per_page(),
                'per_page_options' => fspbx_pagination_options(),
            ],
            'routes' => [
                'current_page' => route('contacts.index'),
                'data_route' => route('contact-book.data'),
                'select_all' => route('contact-book.select.all'),
                'bulk_delete' => route('contact-book.bulk.delete'),
                'store' => route('contact-book.store'),
                'show' => route('contact-book.show', ['contact' => '__CONTACT_UUID__']),
                'destroy' => route('contact-book.destroy', ['contact' => '__CONTACT_UUID__']),
                'organization_options' => route('organizations.index'),
            ],
            'permissions' => [
                'create' => userCheckPermission('contact_add'),
                'update' => userCheckPermission('contact_edit'),
                'destroy' => userCheckPermission('contact_delete'),
            ],
        ]);
    }

    public function getData(Request $request, ContactBookService $service)
    {
        if (! userCheckPermission('contact_view')) {
            return response()->json(['messages' => ['error' => [__('Access denied.')]]], 403);
        }

        $domainUuid = session('domain_uuid');

        $contacts = $this->scoped($request)
            ->select([
                'contacts.contact_uuid',
                'contacts.domain_uuid',
                'contacts.organization_uuid',
                'contacts.owner_user_uuid',
                'contacts.first_name',
                'contacts.last_name',
                'contacts.title',
                'contacts.department',
                'contacts.notes',
                'contacts.created_at',
                'contacts.updated_at',
            ])
            ->with([
                'organization:organization_uuid,name',
                'phones' => fn ($query) => $query->orderBy('created_at')->orderBy('phone_uuid'),
                'emails' => fn ($query) => $query->orderBy('created_at')->orderBy('email_uuid'),
            ])
            ->paginate(fspbx_pagination_per_page($request));

        $contacts->getCollection()->transform(function (Contact $contact) use ($service, $domainUuid) {
            $organizationName = $contact->organization?->name;
            $name = trim(($contact->first_name ?? '') . ' ' . ($contact->last_name ?? ''));

            if ($name === '') {
                $name = $organizationName ?? '';
            }

            $firstPhone = $contact->phones->first();
            $firstEmail = $contact->emails->first();

            return [
                'contact_uuid' => $contact->contact_uuid,
                'name' => $name,
                'first_name' => $contact->first_name,
                'last_name' => $contact->last_name,
                'organization_uuid' => $contact->organization_uuid,
                'organization_name' => $organizationName,
                'phone' => $firstPhone ? $service->formatPhoneNumber($firstPhone->phone_number, $domainUuid) : null,
                'phone_extra' => max(0, $contact->phones->count() - 1),
                'email' => $firstEmail?->email_address,
                'visibility' => $contact->owner_user_uuid === null ? 'shared' : 'private',
                'owner_user_uuid' => $contact->owner_user_uuid,
            ];
        });

        return $contacts;
    }

    public function show(string $contact): JsonResponse
    {
        if (! userCheckPermission('contact_view')) {
            return response()->json(['messages' => ['error' => [__('Access denied.')]]], 403);
        }

        $contactModel = Contact::visibleToUser(session('domain_uuid'), (string) auth()->id())
            ->where('contact_uuid', $contact)
            ->firstOrFail();

        $contactModel->load([
            'organization:organization_uuid,name',
            'phones' => fn ($query) => $query->orderBy('created_at')->orderBy('phone_uuid'),
            'emails' => fn ($query) => $query->orderBy('created_at')->orderBy('email_uuid'),
        ]);

        $organizationName = $contactModel->organization?->name;
        $name = trim(($contactModel->first_name ?? '') . ' ' . ($contactModel->last_name ?? ''));

        if ($name === '') {
            $name = $organizationName ?? '';
        }

        return response()->json([
            'item' => [
                'contact_uuid' => $contactModel->contact_uuid,
                'name' => $name,
                'first_name' => $contactModel->first_name,
                'last_name' => $contactModel->last_name,
                'organization_uuid' => $contactModel->organization_uuid,
                'organization_name' => $organizationName,
                'title' => $contactModel->title,
                'department' => $contactModel->department,
                'notes' => $contactModel->notes,
                'visibility' => $contactModel->owner_user_uuid === null ? 'shared' : 'private',
                'phones' => $contactModel->phones->map(fn ($phone) => [
                    'phone_uuid' => $phone->phone_uuid,
                    'phone_number' => $phone->phone_number,
                    'label' => $phone->label,
                ])->values()->all(),
                'emails' => $contactModel->emails->map(fn ($email) => [
                    'email_uuid' => $email->email_uuid,
                    'email_address' => $email->email_address,
                    'label' => $email->label,
                ])->values()->all(),
            ],
            'routes' => [
                'store_route' => route('contact-book.store'),
                'update_route' => route('contact-book.update', ['contact' => $contactModel->contact_uuid]),
                'organization_options' => route('organizations.index'),
            ],
        ]);
    }

    public function store(StoreContactBookRequest $request, ContactBookService $service): JsonResponse
    {
        try {
            $contact = $service->save($request->validated());

            return response()->json([
                'messages' => ['success' => [__('Contact created successfully.')]],
                'contact_uuid' => $contact->contact_uuid,
            ], 201);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Throwable $e) {
            logger('ContactBookController@store error: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());

            return response()->json(['messages' => ['error' => [__('Failed to create contact.')]]], 500);
        }
    }

    public function update(UpdateContactBookRequest $request, string $contact, ContactBookService $service): JsonResponse
    {
        $contactModel = Contact::visibleToUser(session('domain_uuid'), (string) auth()->id())
            ->where('contact_uuid', $contact)
            ->firstOrFail();

        try {
            $service->save($request->validated(), $contactModel);

            return response()->json(['messages' => ['success' => [__('Contact updated successfully.')]]]);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Throwable $e) {
            logger('ContactBookController@update error: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());

            return response()->json(['messages' => ['error' => [__('Failed to update contact.')]]], 500);
        }
    }

    public function destroy(string $contact, ContactBookService $service): JsonResponse
    {
        if (! userCheckPermission('contact_view') || ! userCheckPermission('contact_delete')) {
            return response()->json(['messages' => ['error' => [__('Access denied.')]]], 403);
        }

        $contactModel = Contact::visibleToUser(session('domain_uuid'), (string) auth()->id())
            ->where('contact_uuid', $contact)
            ->firstOrFail();

        try {
            $service->delete(collect([$contactModel]));

            return response()->json(['messages' => ['success' => [__('Contact deleted successfully.')]]]);
        } catch (\Throwable $e) {
            logger('ContactBookController@destroy error: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());

            return response()->json(['messages' => ['error' => [__('Failed to delete contact.')]]], 500);
        }
    }

    public function selectAll(Request $request): JsonResponse
    {
        if (! userCheckPermission('contact_view')) {
            return response()->json(['messages' => ['error' => [__('Access denied.')]]], 403);
        }

        $items = $this->scoped($request)
            ->select('contacts.contact_uuid')
            ->pluck('contact_uuid');

        return response()->json([
            'items' => $items,
            'messages' => ['success' => [__('All matching contacts selected.')]],
        ]);
    }

    public function bulkDelete(Request $request, ContactBookService $service): JsonResponse
    {
        if (! userCheckPermission('contact_view') || ! userCheckPermission('contact_delete')) {
            return response()->json(['messages' => ['error' => [__('Access denied.')]]], 403);
        }

        $uuids = $request->validate([
            'items' => ['required', 'array'],
            'items.*' => ['uuid'],
        ], ValidationMessages::common(), [
            'items' => __('Contacts'),
            'items.*' => __('Contact'),
        ])['items'];

        $contacts = Contact::visibleToUser(session('domain_uuid'), (string) auth()->id())
            ->whereIn('contact_uuid', $uuids)
            ->get();

        $deleted = $service->delete($contacts);

        return response()->json([
            'messages' => ['success' => [__('Deleted :count contact(s).', ['count' => $deleted])]],
        ]);
    }

    private function scoped(Request $request): QueryBuilder
    {
        $domainUuid = session('domain_uuid');
        $userUuid = (string) auth()->id();

        return QueryBuilder::for(Contact::class)
            ->visibleToUser($domainUuid, $userUuid)
            ->allowedFilters([
                AllowedFilter::callback('search', function ($query, $value) use ($domainUuid) {
                    $needle = trim((string) $value);

                    if ($needle === '') {
                        return;
                    }

                    $like = '%' . mb_strtolower($needle) . '%';
                    $digits = preg_replace('/\D+/', '', $needle);

                    $query->where(function ($query) use ($like, $digits, $domainUuid) {
                        $query->whereRaw("LOWER(COALESCE(contacts.first_name, '')) LIKE ?", [$like])
                            ->orWhereRaw("LOWER(COALESCE(contacts.last_name, '')) LIKE ?", [$like])
                            ->orWhereHas('organization', function ($query) use ($like, $domainUuid) {
                                $query->where('domain_uuid', $domainUuid)
                                    ->whereRaw("LOWER(COALESCE(name, '')) LIKE ?", [$like]);
                            })
                            ->orWhereHas('emails', function ($query) use ($like) {
                                $query->whereRaw("LOWER(COALESCE(email_address, '')) LIKE ?", [$like]);
                            });

                        if ($digits !== '') {
                            $query->orWhereHas('phones', function ($query) use ($digits) {
                                $query->where(
                                    'phone_number',
                                    'like',
                                    '%' . implode('%', str_split($digits)) . '%'
                                );
                            });
                        }
                    });
                }),
                AllowedFilter::callback('visibility', function ($query, $value) use ($userUuid) {
                    $value = strtolower(trim((string) $value));

                    if ($value === 'shared') {
                        $query->whereNull('contacts.owner_user_uuid');
                    } elseif ($value === 'private') {
                        $query->where('contacts.owner_user_uuid', $userUuid);
                    }
                }),
                AllowedFilter::callback('domain_uuid', function ($query, $value) {}),
            ])
            ->allowedSorts([
                AllowedSort::callback('name', function ($query, bool $descending) {
                    $direction = $descending ? 'desc' : 'asc';

                    $query->orderByRaw(
                        "LOWER(COALESCE(NULLIF(TRIM(COALESCE(contacts.last_name, '') || ' ' || COALESCE(contacts.first_name, '')), ''), "
                        . "(SELECT name FROM organizations WHERE organizations.organization_uuid = contacts.organization_uuid), '')) {$direction}"
                    )->orderBy('contacts.contact_uuid');
                }),
                AllowedSort::callback('organization', function ($query, bool $descending) {
                    $direction = $descending ? 'desc' : 'asc';

                    $query->orderByRaw(
                        "LOWER(COALESCE((SELECT name FROM organizations WHERE organizations.organization_uuid = contacts.organization_uuid), '')) {$direction}"
                    )->orderBy('contacts.contact_uuid');
                }),
            ])
            ->defaultSort('name');
    }
}
