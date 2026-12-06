// Введені контакти живуть на рівні сторінки: повернення до вибору часу (кнопка «Змінити», 409) їх не стирає (арх. 11.4).

export type ContactForm = {
    name: string;
    /** 9 цифр після +380. */
    phone: string;
    consent: boolean;
    /** Поле вже покидали з непорожнім значенням — помилку можна показувати, не чекаючи «Записатися». */
    touchedName: boolean;
    touchedPhone: boolean;
};

export const EMPTY_FORM: ContactForm = { name: '', phone: '', consent: false, touchedName: false, touchedPhone: false };
