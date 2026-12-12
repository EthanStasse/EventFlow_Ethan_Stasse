import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting, HttpTestingController } from '@angular/common/http/testing';
import { ActivatedRoute } from '@angular/router';
import { TestBed } from '@angular/core/testing';
import { EventList } from './event-list';

describe('EventList', () => {
  let httpTesting: HttpTestingController;
  let paymentStatus: string | null;
  beforeEach(() => {
    paymentStatus = null;
    TestBed.configureTestingModule({
      imports: [EventList],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        {
          provide: ActivatedRoute,
          useValue: { snapshot: { queryParamMap: { get: () => paymentStatus } } },
        },
      ],
    });
    httpTesting = TestBed.inject(HttpTestingController);
  });

  afterEach(() => httpTesting.verify());

  it('affiche les états, met la liste à jour et présente les erreurs de l’API', () => {
    const fixture = TestBed.createComponent(EventList);

    httpTesting.expectOne('/api/events').flush({
      member: [
        {
          id: 1,
          title: 'Atelier complet',
          description: null,
          startsAt: '2026-12-11T19:00:00+00:00',
          location: 'Salle 101',
          capacity: 1,
          remainingPlaces: 0,
          priceCents: 0,
        },
        {
          id: 2,
          title: 'Concert',
          description: null,
          startsAt: '2026-12-18T20:30:00+00:00',
          location: 'Salle 102',
          capacity: 5,
          remainingPlaces: 2,
          priceCents: 0,
        },
      ],
      totalItems: 2,
    });
    httpTesting.expectOne('/api/me/registrations').flush([
      {
        id: 10,
        eventId: 1,
        eventTitle: 'Atelier complet',
        startsAt: '2026-12-11T19:00:00+00:00',
        createdAt: '2026-12-04T10:00:00+00:00',
        status: 'confirmed',
        expiresAt: null,
      },
    ]);

    fixture.detectChanges();

    const text = (fixture.nativeElement as HTMLElement).textContent ?? '';
    expect(text).toContain('Places restantes : 0');
    expect(text).toContain('Places restantes : 2');
    expect(text).toContain('Complet');
    expect(text).toContain('Inscrit');

    const concertCard = (fixture.nativeElement as HTMLElement).querySelectorAll(
      '.card',
    )[1] as HTMLElement;
    const registerButton = concertCard.querySelector('button') as HTMLButtonElement;
    expect(registerButton.textContent).toContain("S'inscrire");
    registerButton.click();

    httpTesting.expectOne({ method: 'POST', url: '/api/events/2/registrations' }).flush({
      id: 11,
      eventId: 2,
      createdAt: '2026-12-04T10:01:00+00:00',
      status: 'confirmed',
    });
    fixture.detectChanges();

    expect(concertCard.textContent).toContain('Places restantes : 1');
    expect(concertCard.textContent).toContain('Inscrit');
    const cancelButton = concertCard.querySelector('button') as HTMLButtonElement;
    expect(cancelButton.textContent).toContain('Annuler');
    cancelButton.click();

    httpTesting.expectOne({ method: 'DELETE', url: '/api/me/registrations/11' }).flush(null);
    fixture.detectChanges();

    expect(concertCard.textContent).toContain('Places restantes : 2');
    expect(concertCard.textContent).not.toContain('Inscrit');
    expect(concertCard.querySelector('button')?.textContent).toContain("S'inscrire");

    (concertCard.querySelector('button') as HTMLButtonElement).click();
    httpTesting
      .expectOne({ method: 'POST', url: '/api/events/2/registrations' })
      .flush({ detail: 'Cet événement est complet.' }, { status: 409, statusText: 'Conflict' });
    fixture.detectChanges();

    expect(
      (fixture.nativeElement as HTMLElement).querySelector('[role="alert"]')?.textContent,
    ).toContain('Cet événement est complet.');
    expect(concertCard.textContent).toContain('Places restantes : 2');
    expect((concertCard.querySelector('button') as HTMLButtonElement).disabled).toBe(false);
  });

  it('proposes to download the ticket of a confirmed registration and downloads it', () => {
    const urlCtor = URL as unknown as {
      createObjectURL?: unknown;
      revokeObjectURL?: unknown;
    };
    if (urlCtor.createObjectURL === undefined) {
      urlCtor.createObjectURL = () => '';
    }
    if (urlCtor.revokeObjectURL === undefined) {
      urlCtor.revokeObjectURL = () => undefined;
    }
    const createObjectUrl = vi
      .spyOn(URL, 'createObjectURL')
      .mockReturnValue('blob:mock-ticket-url');
    const revokeObjectUrl = vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => undefined);
    const anchor = { href: '', download: '', click: vi.fn() };
    const realCreateElement = document.createElement.bind(document);
    const createElementSpy = vi
      .spyOn(document, 'createElement')
      .mockImplementation(((tag: string) =>
        tag === 'a' ? anchor : realCreateElement(tag)) as typeof document.createElement);

    const fixture = TestBed.createComponent(EventList);
    httpTesting.expectOne('/api/events').flush({
      member: [
        {
          id: 1,
          title: 'Atelier réparation vélo',
          description: null,
          startsAt: '2026-12-11T19:00:00+00:00',
          location: 'Salle 101',
          capacity: 5,
          remainingPlaces: 4,
          priceCents: 0,
        },
      ],
      totalItems: 1,
    });
    httpTesting.expectOne('/api/me/registrations').flush([
      {
        id: 10,
        eventId: 1,
        eventTitle: 'Atelier réparation vélo',
        startsAt: '2026-12-11T19:00:00+00:00',
        createdAt: '2026-12-04T10:00:00+00:00',
        status: 'confirmed',
        expiresAt: null,
      },
    ]);
    fixture.detectChanges();

    const card = (fixture.nativeElement as HTMLElement).querySelector('.card') as HTMLElement;
    const ticketButton = Array.from(card.querySelectorAll('button')).find((button) =>
      button.textContent?.includes('Télécharger mon billet'),
    ) as HTMLButtonElement;
    expect(ticketButton).toBeDefined();
    ticketButton.click();

    httpTesting
      .expectOne({ method: 'GET', url: '/api/me/registrations/10/ticket' })
      .flush(new Blob(['%PDF-mock'], { type: 'application/pdf' }));

    expect(anchor.href).toBe('blob:mock-ticket-url');
    expect(anchor.download).toBe('billet-10.pdf');
    expect(anchor.click).toHaveBeenCalled();
    expect(revokeObjectUrl).toHaveBeenCalledWith('blob:mock-ticket-url');
    createObjectUrl.mockRestore();
    revokeObjectUrl.mockRestore();
    createElementSpy.mockRestore();
  });

  it('explains that the ticket is not ready yet when the download returns 404', () => {
    const fixture = TestBed.createComponent(EventList);
    httpTesting.expectOne('/api/events').flush({
      member: [
        {
          id: 1,
          title: 'Atelier réparation vélo',
          description: null,
          startsAt: '2026-12-11T19:00:00+00:00',
          location: 'Salle 101',
          capacity: 5,
          remainingPlaces: 4,
          priceCents: 0,
        },
      ],
      totalItems: 1,
    });
    httpTesting.expectOne('/api/me/registrations').flush([
      {
        id: 10,
        eventId: 1,
        eventTitle: 'Atelier réparation vélo',
        startsAt: '2026-12-11T19:00:00+00:00',
        createdAt: '2026-12-04T10:00:00+00:00',
        status: 'confirmed',
        expiresAt: null,
      },
    ]);
    fixture.detectChanges();

    const card = (fixture.nativeElement as HTMLElement).querySelector('.card') as HTMLElement;
    const ticketButton = Array.from(card.querySelectorAll('button')).find((button) =>
      button.textContent?.includes('Télécharger mon billet'),
    ) as HTMLButtonElement;
    ticketButton.click();

    httpTesting
      .expectOne({ method: 'GET', url: '/api/me/registrations/10/ticket' })
      .flush(null, { status: 404, statusText: 'Not Found' });
    fixture.detectChanges();

    expect(
      (fixture.nativeElement as HTMLElement).querySelector('[role="alert"]')?.textContent,
    ).toContain('pas encore prêt');
  });

  it('explains that payment confirmation is pending after returning from Checkout', () => {
    paymentStatus = 'success';
    const fixture = TestBed.createComponent(EventList);
    httpTesting.expectOne('/api/events').flush({ member: [], totalItems: 0 });
    httpTesting.expectOne('/api/me/registrations').flush([]);

    fixture.detectChanges();

    expect(
      (fixture.nativeElement as HTMLElement).querySelector('[role="status"]')?.textContent,
    ).toContain('après vérification du paiement');
  });

  it('shows a cancellation message after returning from Checkout', () => {
    paymentStatus = 'cancelled';
    const fixture = TestBed.createComponent(EventList);
    httpTesting.expectOne('/api/events').flush({ member: [], totalItems: 0 });
    httpTesting.expectOne('/api/me/registrations').flush([]);

    fixture.detectChanges();

    expect(
      (fixture.nativeElement as HTMLElement).querySelector('[role="status"]')?.textContent,
    ).toContain('reste réservée jusqu’à l’expiration');
  });
});
