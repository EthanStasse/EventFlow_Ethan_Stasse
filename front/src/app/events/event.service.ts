import { HttpClient } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { map, Observable } from 'rxjs';

/** Forme d'un Event renvoyé par l'API (voir api/src/Entity/Event.php). */
export interface EventItem {
  id: number;
  title: string;
  description: string | null;
  startsAt: string;
  location: string;
  capacity: number;
  remainingPlaces: number;
  priceCents: number;
}

export interface RegistrationItem {
  id: number;
  eventId: number;
  eventTitle: string;
  startsAt: string | null;
  createdAt: string;
  status: string;
  expiresAt: string | null;
}

interface RegistrationCreated {
  id: number;
  eventId: number;
  createdAt: string;
  status: string;
  checkoutUrl?: string;
  expiresAt?: string | null;
}

/** Collection au format JSON-LD / Hydra renvoyée par API Platform. */
interface HydraCollection<T> {
  member: T[];
  totalItems: number;
}

@Injectable({ providedIn: 'root' })
export class EventService {
  private readonly http = inject(HttpClient);

  list(): Observable<EventItem[]> {
    return this.http
      .get<HydraCollection<EventItem>>('/api/events')
      .pipe(map((collection) => collection.member));
  }

  myRegistrations(): Observable<RegistrationItem[]> {
    return this.http.get<RegistrationItem[]>('/api/me/registrations');
  }

  register(eventId: number): Observable<RegistrationCreated> {
    return this.http.post<RegistrationCreated>(`/api/events/${eventId}/registrations`, {});
  }

  cancelRegistration(registrationId: number): Observable<void> {
    return this.http.delete<void>(`/api/me/registrations/${registrationId}`);
  }

  downloadTicket(registrationId: number): Observable<Blob> {
    return this.http.get(`/api/me/registrations/${registrationId}/ticket`, {
      responseType: 'blob',
    });
  }
}
