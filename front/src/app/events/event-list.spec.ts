import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting, HttpTestingController } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { EventList } from './event-list';

describe('EventList', () => {
  let httpTesting: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      imports: [EventList],
      providers: [provideHttpClient(), provideHttpClientTesting()],
    });
    httpTesting = TestBed.inject(HttpTestingController);
  });

  afterEach(() => httpTesting.verify());

  it('affiche les places restantes et les états complet et inscrit', () => {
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
        },
        {
          id: 2,
          title: 'Concert',
          description: null,
          startsAt: '2026-12-18T20:30:00+00:00',
          location: 'Salle 102',
          capacity: 5,
          remainingPlaces: 2,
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
      },
    ]);

    fixture.detectChanges();

    const text = (fixture.nativeElement as HTMLElement).textContent ?? '';
    expect(text).toContain('Places restantes : 0');
    expect(text).toContain('Places restantes : 2');
    expect(text).toContain('Complet');
    expect(text).toContain('Inscrit');
  });
});
