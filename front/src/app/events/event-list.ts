import { HttpErrorResponse } from '@angular/common/http';
import { DatePipe } from '@angular/common';
import { Component, inject, signal } from '@angular/core';
import { forkJoin, map, Observable } from 'rxjs';
import { EventItem, EventService } from './event.service';

@Component({
  selector: 'app-event-list',
  imports: [DatePipe],
  template: `
    <h1>Événements à venir</h1>

    @if (error()) {
      <p class="error" role="alert">{{ error() }}</p>
    } @else if (events() === null) {
      <p>Chargement…</p>
    } @else {
      @if (actionError()) {
        <p class="error" role="alert">{{ actionError() }}</p>
      }
      <ul class="cards">
        @for (event of events(); track event.id) {
          <li class="card">
            <h2>{{ event.title }}</h2>
            <p>{{ event.startsAt | date: 'EEEE d MMMM y, HH:mm' }} · {{ event.location }}</p>
            <p class="muted">Jauge : {{ event.capacity }} places</p>
            <p class="muted">Places restantes : {{ event.remainingPlaces }}</p>
            <div class="statuses">
              @if (event.remainingPlaces === 0) {
                <span class="status status-complete">Complet</span>
              }
              @if (registeredEventIds().has(event.id)) {
                <span class="status status-registered">Inscrit</span>
              }
            </div>
            @if (registeredEventIds().has(event.id)) {
              <button
                type="button"
                [disabled]="pendingEventIds().has(event.id)"
                (click)="toggleRegistration(event)"
              >
                Annuler
              </button>
            } @else if (event.remainingPlaces > 0) {
              <button
                type="button"
                [disabled]="pendingEventIds().has(event.id)"
                (click)="toggleRegistration(event)"
              >
                S'inscrire
              </button>
            }
          </li>
        } @empty {
          <li>Aucun événement pour le moment.</li>
        }
      </ul>
    }
  `,
})
export class EventList {
  protected readonly events = signal<EventItem[] | null>(null);
  protected readonly registeredEventIds = signal<ReadonlyMap<number, number>>(new Map());
  protected readonly pendingEventIds = signal<ReadonlySet<number>>(new Set());
  protected readonly error = signal<string | null>(null);
  protected readonly actionError = signal<string | null>(null);
  private readonly eventService = inject(EventService);

  constructor() {
    forkJoin({
      events: this.eventService.list(),
      registrations: this.eventService.myRegistrations(),
    }).subscribe({
      next: ({ events, registrations }) => {
        this.events.set(events);
        this.registeredEventIds.set(new Map(registrations.map(({ eventId, id }) => [eventId, id])));
      },
      error: () =>
        this.error.set("Impossible de charger les événements. L'API est-elle démarrée ?"),
    });
  }

  protected toggleRegistration(event: EventItem): void {
    if (this.pendingEventIds().has(event.id)) {
      return;
    }

    const registrationId = this.registeredEventIds().get(event.id);
    this.setPending(event.id, true);
    this.actionError.set(null);

    const request: Observable<number | null> =
      registrationId === undefined
        ? this.eventService.register(event.id).pipe(map(({ id }) => id))
        : this.eventService.cancelRegistration(registrationId).pipe(map((): null => null));

    request.subscribe({
      next: (createdRegistrationId) => {
        this.registeredEventIds.update((current) => {
          const next = new Map(current);
          if (createdRegistrationId === null) {
            next.delete(event.id);
          } else {
            next.set(event.id, createdRegistrationId);
          }
          return next;
        });
        this.events.update(
          (events) =>
            events?.map((item) =>
              item.id === event.id
                ? {
                    ...item,
                    remainingPlaces: Math.max(
                      0,
                      item.remainingPlaces + (createdRegistrationId === null ? 1 : -1),
                    ),
                  }
                : item,
            ) ?? null,
        );
        this.setPending(event.id, false);
      },
      error: (error: unknown) => {
        const detail = error instanceof HttpErrorResponse ? error.error?.detail : null;
        this.actionError.set(
          typeof detail === 'string' ? detail : "Impossible de modifier l'inscription. Réessaie.",
        );
        this.setPending(event.id, false);
      },
    });
  }

  private setPending(eventId: number, pending: boolean): void {
    this.pendingEventIds.update((current) => {
      const next = new Set(current);
      if (pending) {
        next.add(eventId);
      } else {
        next.delete(eventId);
      }
      return next;
    });
  }
}
