import { DatePipe } from '@angular/common';
import { Component, inject, signal } from '@angular/core';
import { forkJoin } from 'rxjs';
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
  protected readonly registeredEventIds = signal<ReadonlySet<number>>(new Set());
  protected readonly error = signal<string | null>(null);

  constructor() {
    const eventService = inject(EventService);
    forkJoin({
      events: eventService.list(),
      registrations: eventService.myRegistrations(),
    }).subscribe({
        next: ({ events, registrations }) => {
          this.events.set(events);
          this.registeredEventIds.set(new Set(registrations.map(({ eventId }) => eventId)));
        },
        error: () =>
          this.error.set("Impossible de charger les événements. L'API est-elle démarrée ?"),
      });
  }
}
